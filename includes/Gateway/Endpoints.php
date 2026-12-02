<?php
/**
 * Public endpoints: the notifications of GoPay and Comgate, the buyer's return, the
 * status poll of the thank-you page, and the thank-you safety net.
 *
 * All of them use the query form /?wc-api=<name> rather than /wc-api/<name>/:
 * language plugins with a prefix for every language (Polylang) drop the root wc-api
 * rewrite rule, and the pretty URL lands on a 404.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Core\Plugin;

defined( 'ABSPATH' ) || exit;

class Endpoints {

	/** Tenths of a second a notification waits for the order lock. */
	const WEBHOOK_WAIT = 50;

	public function register(): void {
		add_action( 'woocommerce_api_ccczpay_gopay', array( $this, 'gopay_notification' ) );
		add_action( 'woocommerce_api_ccczpay_comgate', array( $this, 'comgate_notification' ) );
		add_action( 'woocommerce_api_ccczpay_return', array( $this, 'return_from_provider' ) );
		add_action( 'woocommerce_api_ccczpay_status', array( $this, 'status' ) );
		add_action( 'woocommerce_thankyou_' . GoPayMethod::ID, array( $this, 'thankyou' ), 5 );
		add_action( 'woocommerce_thankyou_' . ComgateMethod::ID, array( $this, 'thankyou' ), 5 );
		add_action( 'before_woocommerce_pay', array( $this, 'failed_notice' ) );
	}

	public static function webhook_url( string $provider ): string {
		return add_query_arg( 'wc-api', 'ccczpay_' . $provider, home_url( '/' ) );
	}

	/** The address GoPay is given with a payment; it appends ?id=<payment>. */
	public static function notify_url( \WC_Order $order ): string {
		return add_query_arg(
			array(
				'wc-api'   => 'ccczpay_gopay',
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}

	public static function return_url( \WC_Order $order, string $outcome ): string {
		return add_query_arg(
			array(
				'wc-api'   => 'ccczpay_return',
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
				'outcome'  => $outcome,
			),
			home_url( '/' )
		);
	}

	public static function status_url( \WC_Order $order ): string {
		return add_query_arg(
			array(
				'wc-api'   => 'ccczpay_status',
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}

	// -----------------------------------------------------------------------
	// Notifications
	// -----------------------------------------------------------------------

	/**
	 * GoPay sends GET <notification_url>&id=<payment> when a payment changes. It carries
	 * nothing but the ID, so whoever sends it can only make the shop ask GoPay again.
	 */
	public function gopay_notification(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GoPay sends no nonce; the order key stands in for it.
		$id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		if ( ! preg_match( '/^[0-9]{1,20}$/', $id ) ) {
			// Opened in a browser, or the connection check's ping.
			self::respond( 200, 'GoPay notification endpoint: OK' );
		}

		$order = self::order_from_request();
		if ( ! $order ) {
			self::respond( 403, '' );
		}

		list( $code, $verdict, $noise ) = self::quietly(
			static function () use ( $order, $id ) {
				return self::process( $order, $id );
			}
		);

		$gw = Plugin::gateway( GoPayMethod::ID );
		if ( $gw ) {
			self::log_outcome( $gw, $id, (int) $code, (string) $verdict, (string) $noise );
		}
		self::respond( (int) $code, '' );
	}

	/**
	 * Comgate posts the result as JSON (REST API payments) or as a form (HTTP POST API),
	 * with the connection password in it, and repeats until it gets a 2xx. A wrong
	 * password is refused; a right one still only makes the shop ask Comgate, as the
	 * documentation asks: "the payment status should never be evaluated solely based on
	 * the received notification".
	 */
	public function comgate_notification(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method ) {
			self::respond( 200, 'Comgate notification endpoint: OK' );
		}

		$raw  = (string) file_get_contents( 'php://input' );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$data = array();
			wp_parse_str( $raw, $data );
		}
		$id     = isset( $data['transId'] ) && is_scalar( $data['transId'] ) ? (string) $data['transId'] : '';
		$secret = isset( $data['secret'] ) && is_scalar( $data['secret'] ) ? (string) $data['secret'] : '';

		if ( ! preg_match( '/^[A-Za-z0-9-]{4,40}$/', $id ) ) {
			// Also the connection check's ping: nothing to do, the address answers.
			self::respond( 200, '' );
		}

		$gw = Plugin::gateway( ComgateMethod::ID );
		if ( ! $gw instanceof ComgateMethod || '' === $gw->push_secret() ) {
			self::respond( 503, '' );
		}
		if ( ! hash_equals( $gw->push_secret(), $secret ) ) {
			self::log_outcome( $gw, $id, 401, 'bad_password', '' );
			self::respond( 401, '' );
		}

		list( $code, $verdict, $noise ) = self::quietly(
			static function () use ( $id ) {
				$order = Attempts::find_order( $id );
				if ( ! $order ) {
					// Not a payment of this shop (one connection may serve several systems).
					return array( 200, 'unknown_order' );
				}
				return self::process( $order, $id );
			}
		);

		self::log_outcome( $gw, $id, (int) $code, (string) $verdict, (string) $noise );
		self::respond( (int) $code, '' );
	}

	/**
	 * Anything another plugin prints while the order is updated (a notice from an
	 * order-mail plugin on a site with display_errors on) must not reach the provider.
	 *
	 * @param callable $work Returns [http status, verdict].
	 * @return array{0:int,1:string,2:string} HTTP status, verdict, dropped output.
	 */
	private static function quietly( callable $work ): array {
		ob_start();
		try {
			list( $code, $verdict ) = $work();
		} finally {
			$noise = (string) ob_get_clean();
		}
		return array( (int) $code, (string) $verdict, $noise );
	}

	/**
	 * Read the payment from the API and apply the answer.
	 *
	 * @return array{0:int,1:string} HTTP status for the provider and a verdict for the log.
	 */
	public static function process( \WC_Order $order, string $id ): array {
		$list = Attempts::all( $order );
		if ( ! isset( $list[ $id ] ) ) {
			return array( 200, 'unknown_payment' );
		}
		$provider = Attempts::provider_of( $order, $id );
		if ( ! $provider ) {
			return array( 503, 'gateway_missing' );
		}
		$read = $provider->read( $id );
		if ( empty( $read['ok'] ) ) {
			// The provider itself could not be asked (network, 5xx, a refused key): retry later.
			return array( 503, 'api: ' . (string) ( $read['error'] ?? '' ) );
		}
		$verdict = Settlement::apply( $order, $id, $read, 'notification', self::WEBHOOK_WAIT );
		if ( 'busy' === $verdict || 'retry' === $verdict ) {
			return array( 503, $verdict );
		}
		return array( 200, $verdict );
	}

	private static function log_outcome( Method $gw, string $id, int $code, string $verdict, string $noise ): void {
		$gw->log( 'notification ' . $id . ': ' . $verdict . ' (HTTP ' . $code . ')', $code >= 400 ? 'warning' : 'debug' );
		if ( '' !== trim( $noise ) ) {
			$gw->log( 'notification: output of other code dropped: ' . substr( trim( wp_strip_all_tags( $noise ) ), 0, 300 ) );
		}
	}

	// -----------------------------------------------------------------------
	// Buyer returns
	// -----------------------------------------------------------------------

	public function return_from_provider(): void {
		$order = self::order_from_request();
		if ( ! $order ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the buyer comes back without a nonce; the order key stands in for it, and the value only picks what to look at.
		$outcome = isset( $_GET['outcome'] ) ? sanitize_key( wp_unslash( $_GET['outcome'] ) ) : 'back';

		$state = $order->is_paid() ? 'paid' : 'none';
		if ( ! $order->is_paid() ) {
			// The buyer's browser may arrive a moment before the provider knows the result:
			// three looks within about three seconds, then the thank-you page keeps watching
			// by itself. A cancel gets one look. Only the last look may move a payment in
			// progress to on hold, so a card payment settling right now sends no extra e-mail.
			$looks = 'cancelled' === $outcome ? 1 : 3;
			for ( $try = 1; $try <= $looks; $try++ ) {
				$state = Settlement::sync( $order, $try < $looks ? 'peek' : 'return' );
				$order = Settlement::reload_order( $order->get_id(), $order );
				if ( $order->is_paid() || ! in_array( $state, array( 'pending', 'waiting' ), true ) ) {
					break;
				}
				if ( $try < $looks ) {
					sleep( 1 );
				}
			}
		}

		if ( $order->is_paid() || in_array( $state, array( 'held', 'waiting' ), true ) ) {
			wp_safe_redirect( self::thankyou_url( $order ) );
			exit;
		}

		if ( 'failed' === $state ) {
			wp_safe_redirect( self::retry_url( $order ) );
			exit;
		}

		// Nobody tried to pay (GoPay "created"), or the buyer used the cancel link while the
		// payment is still open: back to the order, where another method can be chosen.
		if ( 'created' === $state || ( 'cancelled' === $outcome && in_array( $state, array( 'pending', 'none', 'error' ), true ) ) ) {
			Settlement::abandoned( $order );
			wp_safe_redirect( self::retry_url( $order ) );
			exit;
		}

		// Comgate sent the buyer to the "pending" address: the money is on its way.
		if ( 'pending' === $outcome && 'pending' === $state ) {
			$id = Attempts::current( $order );
			$gw = '' !== $id ? Attempts::gateway_of( $order, $id ) : null;
			if ( $gw ) {
				Settlement::waiting( $gw, $order, $id );
			}
		}

		// Still open: the thank-you page says so and updates itself.
		wp_safe_redirect( self::thankyou_url( $order ) );
		exit;
	}

	private static function thankyou_url( \WC_Order $order ): string {
		$gw = Plugin::gateway( (string) $order->get_payment_method() );
		return $gw ? $gw->get_return_url( $order ) : $order->get_checkout_order_received_url();
	}

	/** The order page where the buyer can try again or pick another method; the cart stays. */
	private static function retry_url( \WC_Order $order ): string {
		if ( ! $order->needs_payment() ) {
			return $order->get_view_order_url();
		}
		return add_query_arg( 'ccczpay_notice', 'failed', $order->get_checkout_payment_url() );
	}

	/** The order-pay page after a failed or cancelled attempt. */
	public function failed_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the flag only picks a message.
		$why = isset( $_GET['ccczpay_notice'] ) ? sanitize_key( wp_unslash( $_GET['ccczpay_notice'] ) ) : '';
		if ( 'failed' !== $why ) {
			return;
		}
		echo '<div class="woocommerce-error ccczpay-failed" role="alert">' . esc_html__( 'The payment was not completed, so nothing was charged. You can try again or choose another payment method.', 'catcode-czech-payments-for-woocommerce' ) . '</div>';
	}

	// -----------------------------------------------------------------------
	// Thank-you page
	// -----------------------------------------------------------------------

	/**
	 * Safety net: the buyer reached the thank-you page before anything settled the
	 * order. Ask the provider directly; when it is still open, the page watches the status.
	 */
	public function thankyou( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! Attempts::all( $order ) ) {
			return;
		}
		if ( ! $order->is_paid() ) {
			Settlement::sync( $order, 'thankyou' );
			$order = Settlement::reload_order( $order->get_id(), $order );
		}
		$waiting = Attempts::is_waiting( $order );
		if ( $order->is_paid() || $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) || ( $order->has_status( 'on-hold' ) && ! $waiting ) ) {
			return;
		}

		$text = $waiting
			? __( 'We are waiting for the payment to arrive, which can take a while with a bank transfer. This page updates by itself; you will also get an e-mail.', 'catcode-czech-payments-for-woocommerce' )
			: __( 'Your payment is still being confirmed. This page updates by itself; you will also get an e-mail.', 'catcode-czech-payments-for-woocommerce' );
		echo '<p class="ccczpay-pending" role="status">' . esc_html( $text ) . '</p>';

		wp_enqueue_style( 'ccczpay-checkout', CCCZPAY_URL . 'assets/css/checkout.css', array(), CCCZPAY_VERSION );
		wp_enqueue_script( 'ccczpay-pending', CCCZPAY_URL . 'assets/js/pending.js', array(), CCCZPAY_VERSION, true );
		wp_localize_script(
			'ccczpay-pending',
			'catcodeCzPayPending',
			array(
				'statusUrl' => self::status_url( $order ),
				'interval'  => 5000,
				'maxTries'  => 36,
				'i18n'      => array(
					'paid'   => __( 'Payment confirmed — updating the page…', 'catcode-czech-payments-for-woocommerce' ),
					'failed' => __( 'The payment was not completed. Updating the page…', 'catcode-czech-payments-for-woocommerce' ),
					'slow'   => __( 'The payment has not been confirmed yet. We will e-mail you as soon as it is.', 'catcode-czech-payments-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * JSON status for the thank-you page poll. Asks the provider at most once every few
	 * seconds per order, however often the page polls.
	 */
	public function status(): void {
		$order = self::order_from_request();
		if ( ! $order ) {
			wp_send_json( array( 'ok' => false ), 404 );
		}
		if ( ! $order->is_paid() && ! $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			$throttle = 'ccczpay_poll_' . $order->get_id();
			if ( ! get_transient( $throttle ) ) {
				set_transient( $throttle, 1, 8 );
				Settlement::sync( $order, 'poll' );
				$order = Settlement::reload_order( $order->get_id(), $order );
			}
		}
		$settled = $order->is_paid();
		nocache_headers();
		wp_send_json(
			array(
				'ok'     => true,
				'paid'   => $settled,
				'failed' => $order->has_status( array( 'failed', 'cancelled' ) ),
				'status' => $order->get_status(),
			)
		);
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/** The order of ?order_id=…&key=…, only when the key matches. */
	private static function order_from_request(): ?\WC_Order {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the provider and the buyer's browser come back without a nonce; the order key stands in for it.
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return null;
		}
		return $order;
	}

	private static function respond( int $code, string $body ): void {
		nocache_headers();
		status_header( $code );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $body );
		exit;
	}
}
