<?php
/**
 * What the GoPay and Comgate gateways share.
 *
 * Flow: the buyer places the order → the plugin opens a payment server-side and
 * redirects to the page of the provider → the plugin reads the payment back from the
 * API (on the return, on the notification, on the thank-you page). Only a payment the
 * provider itself reports as paid, for the right amount and currency, marks the order
 * paid. See Settlement.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Api\Provider;
use CatCode\CzechPayWC\Support\Crypto;

defined( 'ABSPATH' ) || exit;

abstract class Method extends \WC_Payment_Gateway {

	const ID = '';


	public function __construct() {
		$this->id                 = static::ID;
		$this->method_title       = $this->brand() . ' (CatCode)';
		$this->method_description = sprintf(
			/* translators: %s: payment provider */
			__( 'Cards, Apple Pay, Google Pay, bank buttons and QR payments on the secure %s page. An order is marked paid only when the provider itself confirms the payment, even if the buyer closes the tab before coming back.', 'catcode-czech-payments-for-woocommerce' ),
			$this->brand()
		);
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'encrypt_secret_fields' ) );
	}

	// -----------------------------------------------------------------------
	// What each provider fills in
	// -----------------------------------------------------------------------

	abstract public function brand(): string;

	/** @return array<string,array<string,mixed>> Settings of the account at the provider. */
	abstract protected function account_fields(): array;

	/** @return array<int,string> Fields stored encrypted. */
	abstract protected function secret_fields(): array;

	/**
	 * Fields the connection check takes from the form, even before saving.
	 *
	 * @return array<int,string>
	 */
	abstract public function credential_fields(): array;

	/**
	 * @param bool                 $test   Test mode.
	 * @param array<string,string> $values Field values to use instead of the saved ones.
	 */
	abstract public function provider_for( bool $test, array $values = array() ): Provider;

	/** @param array<string,string> $values Field values to use instead of the saved ones. */
	abstract public function has_credentials( bool $test, array $values = array() ): bool;

	/** @return array<string,string> Methods the merchant can limit the page to: code => name. */
	abstract protected function offer_options(): array;

	/** The name of a method code the provider reports ("PAYMENT_CARD" → "Payment card"). */
	public function method_label( string $code ): string {
		$names = $this->offer_options();
		return isset( $names[ $code ] ) ? (string) $names[ $code ] : $code;
	}

	/** Where the credentials are, and what the provider needs to know about this site. */
	abstract protected function setup_help(): string;

	/** The address the provider calls when a payment changes. */
	abstract public function notification_address(): string;

	/** What to check when the provider refuses the credentials. */
	abstract protected function refused_hint(): string;


	// -----------------------------------------------------------------------
	// Settings
	// -----------------------------------------------------------------------


	public function init_form_fields() {
		$brand  = $this->brand();
		$fields = array(
			'enabled'      => array(
				'title'   => __( 'Enable', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				/* translators: %s: payment provider */
				'label'   => sprintf( __( 'Accept payments with %s', 'catcode-czech-payments-for-woocommerce' ), $brand ),
				'default' => 'no',
			),
			'title'        => array(
				'title'       => __( 'Title', 'catcode-czech-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Payment method name the buyer sees at checkout.', 'catcode-czech-payments-for-woocommerce' ),
				/* translators: %s: payment provider */
				'default'     => sprintf( __( 'Pay online with %s', 'catcode-czech-payments-for-woocommerce' ), $brand ),
				'desc_tip'    => true,
			),
			'description'  => array(
				'title'   => __( 'Description', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'textarea',
				/* translators: %s: payment provider */
				'default' => sprintf( __( 'Card, Apple Pay, Google Pay, bank transfer or QR code. You complete the payment on the secure %s page.', 'catcode-czech-payments-for-woocommerce' ), $brand ),
			),
			'account_title' => array(
				/* translators: %s: payment provider */
				'title'       => sprintf( __( '%s account', 'catcode-czech-payments-for-woocommerce' ), $brand ),
				'type'        => 'title',
				'description' => $this->setup_help(),
			),
		);

		$fields = array_merge( $fields, $this->account_fields() );

		$fields = array_merge(
			$fields,
			array(
				'connection' => array(
					'title' => __( 'Connection check', 'catcode-czech-payments-for-woocommerce' ),
					'type'  => 'ccczpay_check',
				),
				'offered'    => array(
					'title'       => __( 'Offered methods', 'catcode-czech-payments-for-woocommerce' ),
					'type'        => 'multiselect',
					'class'       => 'wc-enhanced-select',
					'options'     => $this->offer_options(),
					'default'     => array(),
					/* translators: %s: payment provider */
					'description' => sprintf( __( 'Leave empty to offer everything enabled on your %s account. A method missing there stays hidden even when selected here.', 'catcode-czech-payments-for-woocommerce' ), $brand ),
				),
			)
		);


		$fields = array_merge(
			$fields,
			array(
				'other_title'     => array(
					'title' => __( 'Orders', 'catcode-czech-payments-for-woocommerce' ),
					'type'  => 'title',
				),
				'complete_status' => array(
					'title'   => __( 'Order status after payment', 'catcode-czech-payments-for-woocommerce' ),
					'type'    => 'select',
					'options' => array(
						'processing' => __( 'Processing', 'catcode-czech-payments-for-woocommerce' ),
						'completed'  => __( 'Completed', 'catcode-czech-payments-for-woocommerce' ),
					),
					'default' => 'processing',
				),
				'debug'           => array(
					'title'   => __( 'Debug log', 'catcode-czech-payments-for-woocommerce' ),
					'type'    => 'checkbox',
					'label'   => __( 'Write every payment step to the WooCommerce log (source: cc-czpay). Secrets are never logged; errors are logged even when this is off.', 'catcode-czech-payments-for-woocommerce' ),
					'default' => 'no',
				),
			)
		);

		$this->form_fields = $fields;
	}

	/**
	 * Secret field: always empty in the page. A stored secret shows as a mark, and only a new
	 * value or the Remove box changes it.
	 */
	public function generate_ccczpay_secret_html( $key, $data ): string {
		$stored = '' !== (string) $this->get_option( $key );

		$original                  = isset( $this->settings[ $key ] ) ? $this->settings[ $key ] : null;
		$this->settings[ $key ]    = '';
		$data['type']              = 'password';
		$data['placeholder']       = $stored ? __( 'saved — leave empty to keep it', 'catcode-czech-payments-for-woocommerce' ) : '';
		$data['custom_attributes'] = array( 'autocomplete' => 'new-password' );
		$html                      = $this->generate_text_html( $key, $data );
		if ( null === $original ) {
			unset( $this->settings[ $key ] );
		} else {
			$this->settings[ $key ] = $original;
		}
		if ( $stored ) {
			$box  = '<label class="ccczpay-secret-remove"><input type="checkbox" name="' . esc_attr( $this->get_field_key( $key ) . '_remove' ) . '" value="1" /> ' . esc_html__( 'Remove the saved value', 'catcode-czech-payments-for-woocommerce' ) . '</label>';
			$html = str_replace( '</fieldset>', $box . '</fieldset>', $html );
		}

		return $html;
	}

	/**
	 * A new secret is taken exactly as pasted, only trimmed (wp_kses_post would turn & into &amp;).
	 * An empty field keeps the saved one.
	 */
	public function validate_ccczpay_secret_field( $key, $value ) {
		$remove = $this->get_field_key( $key ) . '_remove';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the settings nonce before saving.
		if ( ! empty( $_POST[ $remove ] ) ) {
			return '';
		}
		$value = null === $value ? '' : trim( wp_unslash( (string) $value ) );
		return '' === $value ? (string) $this->get_option( $key ) : $value;
	}

	public function generate_ccczpay_check_html( $key, $data ): string {
		unset( $key );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( isset( $data['title'] ) ? $data['title'] : '' ); ?></th>
			<td class="forminp">
				<button type="button" class="button" id="ccczpay-check"><?php esc_html_e( 'Check connection', 'catcode-czech-payments-for-woocommerce' ); ?></button>
				<p class="description" id="ccczpay-check-result"><?php esc_html_e( 'Uses the mode and credentials on this screen, even before you save. No payment is created.', 'catcode-czech-payments-for-woocommerce' ); ?></p>
				<ul class="ccczpay-check-lines" id="ccczpay-check-lines"></ul>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}


	/** @param array<string,mixed> $fields Sanitized settings. */
	public function encrypt_secret_fields( array $fields ): array {
		foreach ( $this->secret_fields() as $name ) {
			if ( ! isset( $fields[ $name ] ) ) {
				continue;
			}
			$raw = (string) $fields[ $name ];
			if ( '' !== $raw && ! Crypto::is_encrypted( $raw ) ) {
				$fields[ $name ] = Crypto::encrypt( $raw );
			}
		}
		return $fields;
	}

	/**
	 * Saving the settings also checks the connection when the credentials or the mode
	 * changed, so a wrong key shows up right here instead of at a buyer's checkout.
	 */
	public function process_admin_options() {
		$prev = get_option( $this->get_option_key(), array() );
		$prev = is_array( $prev ) ? $prev : array();


		$result = parent::process_admin_options();

		$opt = get_option( $this->get_option_key(), array() );
		$opt = is_array( $opt ) ? $opt : array();


		update_option( $this->get_option_key(), $opt, true );
		$this->settings = $opt;


		$this->after_save( $prev );

		return $result;
	}

	/** @param array<string,mixed> $prev Settings before the save. */
	private function after_save( array $prev ): void {
		$changed = (string) ( $prev['testmode'] ?? 'yes' ) !== (string) $this->get_option( 'testmode', 'yes' );
		foreach ( $this->credential_fields() as $name ) {
			$before = (string) ( $prev[ $name ] ?? '' );
			$now    = (string) $this->get_option( $name );
			if ( in_array( $name, $this->secret_fields(), true ) ) {
				$before = Crypto::decrypt( $before );
				$now    = Crypto::decrypt( $now );
			}
			if ( $before !== $now ) {
				$changed = true;
			}
		}
		if ( ! $changed || ! class_exists( '\WC_Admin_Settings' ) ) {
			return;
		}
		if ( ! $this->is_configured() ) {
			\WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: payment provider */
					__( 'The credentials for this mode are not complete. Until then %s stays hidden at checkout.', 'catcode-czech-payments-for-woocommerce' ),
					$this->brand()
				)
			);
			return;
		}
		$check = $this->check_connection();
		if ( $check['ok'] ) {
			\WC_Admin_Settings::add_message( $check['message'] );
		} else {
			\WC_Admin_Settings::add_error( $check['message'] );
		}
	}

	// -----------------------------------------------------------------------
	// Plumbing
	// -----------------------------------------------------------------------

	public function is_test(): bool {
		return 'no' !== $this->get_option( 'testmode', 'yes' );
	}

	public function is_configured(): bool {
		return $this->has_credentials( $this->is_test() );
	}

	public function provider(): Provider {
		return $this->provider_for( $this->is_test() );
	}

	/** A setting that may hold an encrypted value, plain. */
	protected function plain_option( string $key ): string {
		$raw = trim( (string) $this->get_option( $key ) );
		return '' === $raw ? '' : trim( Crypto::decrypt( $raw ) );
	}


	/** Country of the order being paid on the order-pay page, else of the customer. */
	public function current_country(): string {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			if ( $order instanceof \WC_Order ) {
				return strtoupper( (string) $order->get_billing_country() );
			}
		}
		return function_exists( 'WC' ) && WC()->customer ? strtoupper( (string) WC()->customer->get_billing_country() ) : '';
	}

	/** Currency of the order being paid on the order-pay page, else the shop currency. */
	public function current_currency(): string {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			if ( $order instanceof \WC_Order ) {
				return strtoupper( $order->get_currency() );
			}
		}
		return strtoupper( get_woocommerce_currency() );
	}

	/** The total of the order being paid on the order-pay page, else of the cart. */
	private function payable_total(): float {
		// Outside the storefront (the payment methods list in the admin) there is no cart.
		if ( 0 >= absint( get_query_var( 'order-pay' ) ) && ( ! function_exists( 'WC' ) || ! WC()->cart ) ) {
			return 0.0;
		}
		return (float) $this->get_order_total();
	}

	public function is_available() {
		if ( 'yes' !== $this->get_option( 'enabled' ) || ! $this->is_configured() ) {
			return false;
		}
		$provider = $this->provider();
		$currency = $this->current_currency();
		if ( ! in_array( $currency, $provider->currencies(), true ) ) {
			return false;
		}
		$total  = $this->payable_total();
		$limits = $provider->limits( $currency );
		if ( $total > 0 && $limits ) {
			$minor = $provider->minor( $total, $currency );
			if ( $minor < $limits['min'] || $minor > $limits['max'] ) {
				return false;
			}
		}
		return parent::is_available();
	}

	/**
	 * Debug lines only when the debug log is on; warnings and errors always.
	 */
	public function log( string $message, string $level = 'debug' ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( 'debug' === $level && 'yes' !== $this->get_option( 'debug' ) ) {
			return;
		}
		wc_get_logger()->log( in_array( $level, array( 'debug', 'info', 'notice', 'warning', 'error' ), true ) ? $level : 'debug', $this->brand() . ': ' . $message, array( 'source' => 'cc-czpay' ) );
	}

	/**
	 * What to tell about a failed call. Shop managers get the reason; buyers a plain
	 * "try again": the reason itself is in the order notes and the log.
	 */
	public function friendly_error( string $technical, int $code ): string {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			/* translators: %s: payment provider */
			return sprintf( __( '%s is not available right now. Please try again in a minute or choose another payment method.', 'catcode-czech-payments-for-woocommerce' ), $this->brand() );
		}
		if ( 0 === $code ) {
			/* translators: 1: payment provider, 2: connection error */
			return sprintf( __( '%1$s could not be reached from this server: %2$s', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), $technical );
		}
		/* translators: 1: payment provider, 2: error returned by the provider */
		return sprintf( __( '%1$s answered: %2$s', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), $technical );
	}

	// -----------------------------------------------------------------------
	// Checkout
	// -----------------------------------------------------------------------

	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
	}

	/** The method chosen at checkout, '' when the buyer chooses on the page of the provider. */
	private function posted_choice(): string {
		$choice = '';
		return $choice;
	}

	/** Placing the order sends the buyer to the page of the provider. */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		// Guard against paying one order twice (browser back button, double click).
		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		$provider = $this->provider();
		if ( ! in_array( strtoupper( $order->get_currency() ), $provider->currencies(), true ) ) {
			/* translators: 1: payment provider, 2: currency */
			wc_add_notice( sprintf( __( '%1$s does not accept payments in %2$s.', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), strtoupper( $order->get_currency() ) ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! $order->has_status( 'pending' ) ) {
			/* translators: %s: payment provider */
			$order->update_status( 'pending', sprintf( __( 'Awaiting the %s payment.', 'catcode-czech-payments-for-woocommerce' ), $this->brand() ) );
		}

		$started = Attempts::start( $this, $order, $this->posted_choice() );
		if ( ! empty( $started['settled'] ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( empty( $started['url'] ) ) {
			wc_add_notice( (string) ( $started['error'] ?? $this->friendly_error( '', 200 ) ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => (string) $started['url'],
		);
	}


	// -----------------------------------------------------------------------
	// Connection check
	// -----------------------------------------------------------------------

	/**
	 * Ask the provider which methods the account has. Without arguments the saved mode
	 * and credentials are checked; the settings screen passes what is on the form.
	 *
	 * @param bool|null            $test   Test mode.
	 * @param array<string,string> $values Field values to use instead of the saved ones.
	 * @return array{ok:bool, message:string, lines:array<int,string>}
	 */
	public function check_connection( ?bool $test = null, array $values = array() ): array {
		$test = null !== $test ? $test : $this->is_test();

		if ( ! $this->has_credentials( $test, $values ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Fill in the credentials for this mode first.', 'catcode-czech-payments-for-woocommerce' ),
				'lines'   => array(),
			);
		}

		$provider = $this->provider_for( $test, $values );
		$shop     = strtoupper( get_woocommerce_currency() );
		$currency = in_array( $shop, $provider->currencies(), true ) ? $shop : 'CZK';
		$resp     = $provider->methods( $currency, '', 'en', Provider::TIMEOUT );
		$this->log( 'check: HTTP ' . (int) $resp['code'] );

		if ( ! $resp['ok'] ) {
			if ( 0 === (int) $resp['code'] ) {
				/* translators: 1: payment provider, 2: connection error */
				$text = sprintf( __( '%1$s could not be reached from this server: %2$s', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), $resp['error'] );
			} else {
				/* translators: 1: payment provider, 2: error returned by the provider */
				$text = sprintf( __( '%1$s answered: %2$s', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), $resp['error'] ) . ' ' . $this->refused_hint();
			}
			return array(
				'ok'      => false,
				'message' => $text,
				'lines'   => array(),
			);
		}

		$lines = array();
		/* translators: %d: number of payment methods */
		$lines[] = sprintf( __( 'Payment methods enabled on the account: %d.', 'catcode-czech-payments-for-woocommerce' ), count( $resp['methods'] ) );
		if ( $shop !== $currency ) {
			/* translators: 1: payment provider, 2: shop currency */
			$lines[] = sprintf( __( 'Warning: %1$s does not take %2$s, the currency of this shop. The method stays hidden at checkout.', 'catcode-czech-payments-for-woocommerce' ), $this->brand(), $shop );
		}

		$ping = wp_remote_post(
			$this->notification_address(),
			array(
				'timeout' => 5,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => '{"ping":"catcode"}',
			)
		);
		if ( is_wp_error( $ping ) || 200 !== (int) wp_remote_retrieve_response_code( $ping ) ) {
			$why = is_wp_error( $ping ) ? $ping->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $ping );
			/* translators: %s: error */
			$lines[] = sprintf( __( 'The site did not answer a test request to its own notification address (%s). If a security plugin or firewall blocks it, an order whose buyer closed the tab stays unpaid until someone re-checks it: let requests to it through.', 'catcode-czech-payments-for-woocommerce' ), $why );
		}

		return array(
			'ok'      => true,
			'message' => $test
				/* translators: %s: payment provider */
				? sprintf( __( 'Connected to %s in test mode: no real money moves.', 'catcode-czech-payments-for-woocommerce' ), $this->brand() )
				/* translators: %s: payment provider */
				: sprintf( __( 'Connected to %s live: payments are real.', 'catcode-czech-payments-for-woocommerce' ), $this->brand() ),
			'lines'   => $lines,
		);
	}
}
