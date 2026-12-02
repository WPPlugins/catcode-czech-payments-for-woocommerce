<?php
/**
 * Payment attempts of a WooCommerce order.
 *
 * Every attempt is its own payment at the provider. All IDs ever issued stay on the
 * order with what they were issued for, so a late notification of an older attempt
 * is still matched to its order and checked against its own amount, even after the
 * buyer switched between GoPay and Comgate. Before a new attempt the previous one is
 * read back: if it has been paid meanwhile it is settled; if it is still open it is
 * closed at Comgate, and reused at GoPay, which has no call that closes a payment.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Api\Provider;
use CatCode\CzechPayWC\Core\Plugin;
use CatCode\CzechPayWC\Support\Lock;

defined( 'ABSPATH' ) || exit;

class Attempts {

	/** Every attempt of the order: id => {gw, amount, currency, test, at, url, choice, waiting}. */
	const META_LIST = '_ccczpay_attempts';

	/** The attempt in progress. */
	const META_CURRENT = '_ccczpay_current';

	/** One row per payment ID, for finding the order of a Comgate notification. */
	const META_ID = '_ccczpay_payment_id';

	/** Last start error written to the order notes (no repeats on retry). */
	const META_LAST_ERROR = '_ccczpay_last_error';

	/** How many attempts per order are remembered. */
	const KEEP = 30;

	/** @return array<string,array<string,mixed>> */
	public static function all( \WC_Order $order ): array {
		$list = $order->get_meta( self::META_LIST );
		return is_array( $list ) ? $list : array();
	}

	public static function current( \WC_Order $order ): string {
		return (string) $order->get_meta( self::META_CURRENT );
	}

	/** The gateway an attempt was made with. */
	public static function gateway_of( \WC_Order $order, string $id ): ?Method {
		$list = self::all( $order );
		return isset( $list[ $id ]['gw'] ) ? Plugin::gateway( (string) $list[ $id ]['gw'] ) : null;
	}

	/**
	 * The client for one attempt: a payment started in test mode stays in test mode even
	 * when the shop has gone live since, and the other way round.
	 */
	public static function provider_of( \WC_Order $order, string $id ): ?Provider {
		$gw = self::gateway_of( $order, $id );
		if ( ! $gw ) {
			return null;
		}
		$list = self::all( $order );
		return $gw->provider_for( ! empty( $list[ $id ]['test'] ) );
	}

	/** The order a payment ID was issued for. */
	public static function find_order( string $id ): ?\WC_Order {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				// Top-level meta_key/meta_value: the posts order storage drops meta_query, these work on both.
				'meta_key'   => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- rare: one lookup per notification.
				'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$order  = is_array( $orders ) && $orders ? reset( $orders ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		// One order keeps a row per payment attempt; the ID must be one of them.
		foreach ( $order->get_meta( self::META_ID, false ) as $meta ) {
			if ( (string) $meta->value === $id ) {
				return $order;
			}
		}
		return null;
	}

	/** Whether the money of an attempt is on its way (for example a bank transfer). */
	public static function is_waiting( \WC_Order $order ): bool {
		$list = self::all( $order );
		$id   = self::current( $order );
		return '' !== $id && ! empty( $list[ $id ]['waiting'] );
	}

	/**
	 * Open a payment for this order.
	 *
	 * @return array<string,mixed> {url} to send the buyer to, {settled: true} when an
	 *                             earlier attempt turned out to be paid, or {error}.
	 */
	public static function start( Method $gw, \WC_Order $order, string $choice ): array {
		// A double click or two tabs must not open two attempts side by side.
		$lock = 'ccczpay_start_' . $order->get_id();
		$held = Lock::wait( $lock, 250 );
		try {
			$order = Settlement::reload_order( $order->get_id(), $order );
			$prior = self::deal_with_current( $gw, $order, $choice );
			if ( $prior ) {
				return $prior;
			}
			return self::create( $gw, $order, $choice );
		} finally {
			if ( $held ) {
				Lock::release( $lock );
			}
		}
	}

	/**
	 * Deal with the attempt that is still open, if any.
	 *
	 * @return array<string,mixed> {settled: true} or {url} when no new attempt is needed, else [].
	 */
	private static function deal_with_current( Method $gw, \WC_Order $order, string $choice ): array {
		$id = self::current( $order );
		if ( '' === $id ) {
			return array();
		}
		$provider = self::provider_of( $order, $id );
		if ( ! $provider ) {
			return array();
		}

		$read = $provider->read( $id );
		if ( ! empty( $read['ok'] ) ) {
			$state = (string) $read['state'];
			if ( in_array( $state, array( 'paid', 'authorized', 'waiting' ), true ) ) {
				Settlement::apply( $order, $id, $read, 'start' );
				$order = Settlement::reload_order( $order->get_id(), $order );
				if ( $order->is_paid() || $order->has_status( 'on-hold' ) ) {
					return array( 'settled' => true );
				}
				return array();
			}
			if ( ! in_array( $state, array( 'created', 'pending' ), true ) ) {
				return array();
			}
		}

		if ( $provider->can_close() ) {
			$closed = $provider->close( $id );
			$gw->log( 'attempt ' . $id . ' of order #' . $order->get_id() . ' closed before a new one: HTTP ' . (int) $closed['code'] );
			return array();
		}

		// Nothing closes an open GoPay payment: the same one is offered again, as long as
		// it is for the same money and the same choice. Otherwise an old tab stays payable
		// until it expires; if it is paid, the order note says there is a second payment.
		$list = self::all( $order );
		$open = $list[ $id ] ?? array();
		if (
			! empty( $read['ok'] )
			&& 'created' === $read['state']
			&& ! empty( $open['url'] )
			&& (string) ( $open['gw'] ?? '' ) === $gw->id
			&& (bool) ( $open['test'] ?? false ) === $gw->is_test()
			&& (int) ( $open['amount'] ?? 0 ) === $provider->minor( (float) $order->get_total(), strtoupper( $order->get_currency() ) )
			&& (string) ( $open['currency'] ?? '' ) === strtoupper( $order->get_currency() )
			&& (string) ( $open['choice'] ?? '' ) === $choice
		) {
			return array( 'url' => (string) $open['url'] );
		}
		return array();
	}

	/** @return array<string,mixed> See start(). */
	private static function create( Method $gw, \WC_Order $order, string $choice ): array {
		$provider = $gw->provider();
		$payload  = Payload::build( $gw, $provider, $order, $choice );
		$resp     = $provider->create( $payload );

		if ( ! $resp['ok'] ) {
			$technical = (string) $resp['error'];
			$gw->log( 'create payment for #' . $order->get_id() . ' failed: HTTP ' . (int) $resp['code'] . ' ' . $technical, 'error' );
			if ( (string) $order->get_meta( self::META_LAST_ERROR ) !== $technical ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: payment provider, 2: error returned by the provider */
						__( '%1$s: the payment could not be started — %2$s', 'catcode-czech-payments-for-woocommerce' ),
						$gw->brand(),
						$technical
					)
				);
				$order->update_meta_data( self::META_LAST_ERROR, $technical );
				$order->save();
			}
			return array( 'error' => $gw->friendly_error( $technical, (int) $resp['code'] ) );
		}

		$id          = (string) $resp['id'];
		$list        = self::all( $order );
		$list[ $id ] = array(
			'gw'       => $gw->id,
			'amount'   => (int) $payload['amount'],
			'currency' => (string) $payload['currency'],
			'test'     => $gw->is_test() ? 1 : 0,
			'at'       => time(),
			'url'      => esc_url_raw( (string) $resp['url'] ),
			'choice'   => (string) $payload['choice'],
		);
		if ( count( $list ) > self::KEEP ) {
			$list = array_slice( $list, -self::KEEP, null, true );
		}

		$order->update_meta_data( self::META_LIST, $list );
		$order->update_meta_data( self::META_CURRENT, $id );
		$order->add_meta_data( self::META_ID, $id );
		$order->delete_meta_data( self::META_LAST_ERROR );
		$order->save();

		$gw->log( 'payment ' . $id . ' (' . $payload['amount'] . ' ' . $payload['currency'] . ') created for order #' . $order->get_id() );

		return array( 'url' => (string) $resp['url'] );
	}

	/** Remember that the money of an attempt is on its way. */
	public static function mark_waiting( \WC_Order $order, string $id ): void {
		$list = self::all( $order );
		if ( isset( $list[ $id ] ) ) {
			$list[ $id ]['waiting'] = 1;
			$order->update_meta_data( self::META_LIST, $list );
		}
	}

	/** The next payment attempt opens a new payment. */
	public static function forget( \WC_Order $order ): void {
		$order->delete_meta_data( self::META_CURRENT );
	}
}
