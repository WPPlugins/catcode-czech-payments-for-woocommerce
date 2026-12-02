<?php
/**
 * Settling orders from payments.
 *
 * The only source of truth is a payment read from the API of the provider with the
 * shop's own credentials: never the browser, never the body of a notification. Every
 * path (the notification, the buyer's return, the thank-you page, the re-check action,
 * the background check) ends in apply(), which runs under one lock per order and on a
 * fresh copy of the order, so a payment is applied exactly once: one note, one stock
 * reduction, one set of e-mails.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Admin\Notice;
use CatCode\CzechPayWC\Support\Lock;

defined( 'ABSPATH' ) || exit;

class Settlement {

	/** Attempts whose result has been applied to the order: id => how. */
	const META_DONE = '_ccczpay_done';

	/** Last state noted per attempt, so repeated notifications add no notes. */
	const META_SEEN = '_ccczpay_seen';

	/** The payment that paid the order. */
	const META_PAID_ID = '_ccczpay_paid_id';

	/** Amount received, in minor units. */
	const META_PAID_AMOUNT = '_ccczpay_paid_amount';

	/** Tenths of a second to wait for the order lock. */
	const WAIT = 150;

	/** An amount in minor units, in the format of the shop, as plain text. */
	public static function money( int $minor, string $currency ): string {
		// Plain text: WooCommerce shows refund errors in a JavaScript alert, where an entity stays as typed.
		return html_entity_decode( wp_strip_all_tags( wc_price( $minor / 100, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	// -----------------------------------------------------------------------
	// Applying a payment to its order
	// -----------------------------------------------------------------------

	/**
	 * Apply one payment, fresh from the API, to its order.
	 *
	 * @param array<string,mixed> $read Result of Provider::read().
	 * @param string              $via  Where the answer came from. "peek" looks without
	 *                                  moving a payment in progress to on hold: the
	 *                                  result of a card payment follows within seconds.
	 * @param int                 $wait Tenths of a second to wait for the order lock.
	 * @return string Verdict: paid, repeat, held, extra_payment, mismatch, waiting, created,
	 *                pending, cancelled, cancelled_repeat, cancelled_ignored, refunded,
	 *                refunded_outside, unknown_payment, busy…
	 */
	public static function apply( \WC_Order $order, string $id, array $read, string $via, int $wait = self::WAIT ): string {
		$list = Attempts::all( $order );
		// The list is the binding, not the order's current payment method: the buyer may
		// have switched to another method after paying here.
		if ( '' === $id || ! isset( $list[ $id ] ) ) {
			return 'unknown_payment';
		}
		$gw = Attempts::gateway_of( $order, $id );
		if ( ! $gw ) {
			return 'unknown_payment';
		}

		$lock = 'ccczpay_apply_' . $order->get_id();
		if ( ! Lock::wait( $lock, $wait ) ) {
			// Another request is updating this order right now.
			return 'busy';
		}
		try {
			$order = self::reload_order( $order->get_id(), $order );
			$list  = Attempts::all( $order );
			return self::apply_locked( $gw, $order, $id, $read, $list[ $id ] ?? array(), $via );
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * @param array<string,mixed> $read   Result of Provider::read().
	 * @param array<string,mixed> $issued What this attempt was created for.
	 */
	private static function apply_locked( Method $gw, \WC_Order $order, string $id, array $read, array $issued, string $via ): string {
		$done = $order->get_meta( self::META_DONE );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $id ] ) ) {
			return self::after_done( $gw, $order, $id, $read );
		}

		$state = (string) ( $read['state'] ?? 'pending' );

		switch ( $state ) {
			case 'paid':
				return self::paid( $gw, $order, $id, $read, $issued, $via );
			case 'partially_refunded':
			case 'refunded':
				// Paid and refunded before any report reached the shop. A partial refund
				// leaves money with the shop, so that one still counts as paid.
				if ( 'partially_refunded' === $state ) {
					return self::paid( $gw, $order, $id, $read, $issued, $via );
				}
				self::mark_done( $order, $id, 'refunded' );
				$order->save();
				return self::after_done( $gw, $order, $id, $read );
			case 'waiting':
				return 'peek' === $via ? 'waiting' : self::waiting( $gw, $order, $id );
			case 'cancelled':
				return self::cancelled( $gw, $order, $id, $read );
			case 'created':
				return 'created';
		}
		return 'pending';
	}

	/**
	 * A later report about a payment already applied. The only thing worth telling the
	 * merchant: a refund made outside the order screen, which WooCommerce cannot know.
	 *
	 * @param array<string,mixed> $read Result of Provider::read().
	 */
	private static function after_done( Method $gw, \WC_Order $order, string $id, array $read ): string {
		$state = (string) ( $read['state'] ?? '' );
		if ( ! in_array( $state, array( 'refunded', 'partially_refunded' ), true ) || (float) $order->get_total_refunded() > 0 ) {
			return 'repeat';
		}
		$seen = $order->get_meta( self::META_SEEN );
		$seen = is_array( $seen ) ? $seen : array();
		if ( ( $seen[ $id ] ?? '' ) === $state ) {
			return 'repeat';
		}
		$seen[ $id ] = $state;
		$order->update_meta_data( self::META_SEEN, $seen );
		$order->add_order_note(
			sprintf(
				/* translators: 1: payment provider, 2: payment ID */
				__( '%1$s reports a refund of payment %2$s made outside this order screen. Update the order status yourself if needed.', 'catcode-czech-payments-for-woocommerce' ),
				$gw->brand(),
				$id
			)
		);
		$order->save();
		return 'refunded_outside';
	}

	/**
	 * The money has arrived.
	 *
	 * @param array<string,mixed> $read   Result of Provider::read().
	 * @param array<string,mixed> $issued What this attempt was created for.
	 */
	public static function paid( Method $gw, \WC_Order $order, string $id, array $read, array $issued, string $via ): string {
		$currency = '' !== (string) ( $read['currency'] ?? '' ) ? strtoupper( (string) $read['currency'] ) : strtoupper( $order->get_currency() );
		$amount   = (int) ( $read['amount'] ?? 0 );
		$test     = ! empty( $issued['test'] );
		$provider = $gw->provider_for( $test );

		if ( self::settled_already( $order, $id ) ) {
			if ( (string) $order->get_meta( self::META_PAID_ID ) === $id ) {
				self::mark_done( $order, $id, 'paid' );
				$order->save();
				return 'repeat';
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: payment provider, 2: amount, 3: payment ID */
					__( '%1$s reports one more payment of %2$s (%3$s) for an order that is already paid. Check the portal and refund the extra payment.', 'catcode-czech-payments-for-woocommerce' ),
					$gw->brand(),
					self::money( $amount, $currency ),
					$id
				)
			);
			self::mark_done( $order, $id, 'paid' );
			$order->save();
			return 'extra_payment';
		}

		self::mark_done( $order, $id, 'paid' );
		$order->update_meta_data( self::META_PAID_ID, $id );
		$order->update_meta_data( self::META_PAID_AMOUNT, $amount );
		$order->update_meta_data( '_ccczpay_gateway', $gw->id );
		$order->update_meta_data( '_ccczpay_method', sanitize_text_field( (string) ( $read['method'] ?? '' ) ) );
		$order->update_meta_data( '_ccczpay_test', $test ? '1' : '0' );

		$due_currency = strtoupper( $order->get_currency() );
		$due          = $provider->minor( (float) $order->get_total(), $due_currency );
		// A test payment must never pay an order that was sent to the live gateway.
		$fake = true === ( $read['test'] ?? null ) && ! $test;
		if ( $due_currency !== $currency || $amount < $due || $fake ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: payment provider, 2: amount received, 3: amount due, 4: " — test mode, no real money" or "" */
					__( '%1$s: the payment does not match the order (received %2$s, due %3$s%4$s). Check it in the portal before shipping.', 'catcode-czech-payments-for-woocommerce' ),
					$gw->brand(),
					self::money( $amount, $currency ),
					self::money( $due, $due_currency ),
					$fake ? ' — ' . __( 'test mode, no real money', 'catcode-czech-payments-for-woocommerce' ) : ''
				)
			);
			$order->save();
			return 'mismatch';
		}

		$was_cancelled = $order->has_status( 'cancelled' );
		if ( $order->get_payment_method() !== $gw->id ) {
			$order->set_payment_method( $gw );
		}
		Attempts::forget( $order );
		$order->save();

		self::complete( $gw, $order, $id );
		Notice::mark_success();

		$method = sanitize_text_field( (string) ( $read['method'] ?? '' ) );
		$order->add_order_note(
			sprintf(
				/* translators: 1: payment provider, 2: amount, 3: payment method or "", 4: payment ID, 5: " — test mode, no real money" or "" */
				__( '%1$s: payment received — %2$s%3$s, payment %4$s%5$s.', 'catcode-czech-payments-for-woocommerce' ),
				$gw->brand(),
				self::money( $amount, $currency ),
				'' !== $method ? ', ' . $gw->method_label( $method ) : '',
				$id,
				$test ? ' — ' . __( 'test mode, no real money', 'catcode-czech-payments-for-woocommerce' ) : ''
			)
		);
		if ( $was_cancelled ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: payment provider */
					__( '%s: the order had been cancelled before the payment was confirmed, so it is now marked paid again. Check the stock of its products.', 'catcode-czech-payments-for-woocommerce' ),
					$gw->brand()
				)
			);
		}
		$order->save();

		$gw->log( 'order #' . $order->get_id() . ' paid by ' . $id . ' via ' . $via );
		return 'paid';
	}

	private static function settled_already( \WC_Order $order, string $id ): bool {
		return $order->is_paid() || $order->has_status( 'refunded' );
	}

	/**
	 * payment_complete() leaves an order that is already "completed" alone and would
	 * not record the transaction, so that is done by hand.
	 */
	private static function complete( Method $gw, \WC_Order $order, string $id ): void {
		$target = 'completed' === $gw->get_option( 'complete_status', 'processing' ) ? 'completed' : '';
		$force  = static function () use ( $target ) {
			return $target;
		};
		if ( '' !== $target ) {
			add_filter( 'woocommerce_payment_complete_order_status', $force, 999 );
		}
		try {
			$order->payment_complete( $id );
		} finally {
			if ( '' !== $target ) {
				remove_filter( 'woocommerce_payment_complete_order_status', $force, 999 );
			}
		}
		if ( $id !== (string) $order->get_transaction_id() ) {
			$order->set_transaction_id( $id );
			if ( ! $order->get_date_paid( 'edit' ) ) {
				$order->set_date_paid( time() );
			}
			$order->save();
		}
	}

	/**
	 * The buyer has paid or is paying and the result is days away (an offline bank
	 * transfer, for example). The order moves to on hold: stock stays reserved, and
	 * WooCommerce's "unpaid order" timer, which cancels pending orders within the hour,
	 * does not cancel an order whose money is on its way.
	 */
	public static function waiting( Method $gw, \WC_Order $order, string $id ): string {
		if ( Attempts::current( $order ) !== $id || $order->get_payment_method() !== $gw->id ) {
			return 'pending';
		}
		Attempts::mark_waiting( $order, $id );
		if ( $order->has_status( array( 'pending', 'failed' ) ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: payment provider, 2: payment ID */
					__( '%1$s: the buyer has chosen how to pay and the result is not known yet (payment %2$s). The order will update by itself when it is.', 'catcode-czech-payments-for-woocommerce' ),
					$gw->brand(),
					$id
				)
			);
		}
		$order->save();
		return 'waiting';
	}

	/**
	 * Declined, cancelled or expired.
	 *
	 * @param array<string,mixed> $read Result of Provider::read().
	 */
	private static function cancelled( Method $gw, \WC_Order $order, string $id, array $read ): string {
		$seen = $order->get_meta( self::META_SEEN );
		$seen = is_array( $seen ) ? $seen : array();
		if ( 'cancelled' === ( $seen[ $id ] ?? '' ) ) {
			return 'cancelled_repeat';
		}
		$seen[ $id ] = 'cancelled';
		if ( count( $seen ) > Attempts::KEEP ) {
			$seen = array_slice( $seen, -Attempts::KEEP, null, true );
		}
		$order->update_meta_data( self::META_SEEN, $seen );

		$current = Attempts::current( $order ) === $id;
		if ( $current ) {
			Attempts::forget( $order );
		}


		if ( $order->is_paid() || $gw->id !== $order->get_payment_method() ) {
			// A later attempt paid, or the buyer chose another method: an old attempt
			// running out must not mark that order failed.
			$order->save();
			return 'cancelled_ignored';
		}

		$reason = sanitize_text_field( (string) ( $read['reason'] ?? '' ) );
		$note   = sprintf(
			/* translators: 1: payment provider, 2: payment ID, 3: " (reason)" or "" */
			__( '%1$s: payment %2$s was not completed%3$s. The buyer can try again from the order page.', 'catcode-czech-payments-for-woocommerce' ),
			$gw->brand(),
			$id,
			'' !== $reason ? ' (' . $reason . ')' : ''
		);
		if ( $current && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$order->update_status( 'failed', $note );
		} else {
			$order->add_order_note( $note );
		}
		$order->save();
		return 'cancelled';
	}

	/** The buyer came back without paying while the payment is still open. */
	public static function abandoned( \WC_Order $order ): void {
		$id = Attempts::current( $order );
		$gw = '' !== $id ? Attempts::gateway_of( $order, $id ) : null;
		if ( ! $gw || ! $order->has_status( 'pending' ) ) {
			return;
		}
		$order->update_status(
			'failed',
			sprintf(
				/* translators: 1: payment provider, 2: payment ID */
				__( '%1$s: the buyer left the payment page without paying (payment %2$s). They can try again from the order page.', 'catcode-czech-payments-for-woocommerce' ),
				$gw->brand(),
				$id
			)
		);
		$gw->log( 'order #' . $order->get_id() . ': buyer came back without paying' );
	}

	public static function mark_done( \WC_Order $order, string $id, string $how ): void {
		$done        = $order->get_meta( self::META_DONE );
		$done        = is_array( $done ) ? $done : array();
		$done[ $id ] = $how;
		$order->update_meta_data( self::META_DONE, $done );
	}

	// -----------------------------------------------------------------------
	// Asking the provider
	// -----------------------------------------------------------------------

	/**
	 * Ask about the order's latest attempts and apply what the provider says.
	 *
	 * @return string State of the newest attempt: paid | held | waiting | created | pending | failed | none | error.
	 */
	public static function sync( \WC_Order $order, string $via = 'sync' ): string {
		$list = Attempts::all( $order );
		if ( ! $list ) {
			return 'none';
		}
		$done = $order->get_meta( self::META_DONE );
		$done = is_array( $done ) ? $done : array();

		$ids = array();
		foreach ( array_reverse( array_keys( $list ) ) as $id ) {
			if ( ! isset( $done[ $id ] ) ) {
				$ids[] = (string) $id;
			}
			if ( count( $ids ) >= 3 ) {
				break;
			}
		}

		$result = 'none';
		foreach ( $ids as $index => $id ) {
			$provider = Attempts::provider_of( $order, $id );
			$gw       = Attempts::gateway_of( $order, $id );
			if ( ! $provider || ! $gw ) {
				continue;
			}
			$read = $provider->read( $id );
			if ( empty( $read['ok'] ) ) {
				$gw->log( 'sync order #' . $order->get_id() . ', payment ' . $id . ': ' . (string) ( $read['error'] ?? '' ), 'error' );
				if ( 0 === $index ) {
					$result = 'error';
				}
				continue;
			}
			$verdict = self::apply( $order, $id, $read, $via );
			$gw->log( 'sync order #' . $order->get_id() . ', payment ' . $id . ': ' . (string) $read['state'] . ' → ' . $verdict );
			if ( 'paid' === $verdict || 'held' === $verdict ) {
				return $verdict;
			}
			if ( 0 === $index ) {
				$result = self::result( $verdict );
			}
		}
		return $result;
	}

	/** What a verdict means to the caller. */
	private static function result( string $verdict ): string {
		$map = array(
			'cancelled'         => 'failed',
			'cancelled_repeat'  => 'failed',
			'cancelled_ignored' => 'failed',
			'released'          => 'failed',
			'extra_payment'     => 'paid',
			'repeat'            => 'paid',
			'mismatch'          => 'held',
			'waiting'           => 'waiting',
			'created'           => 'created',
		);
		return $map[ $verdict ] ?? 'pending';
	}

	// -----------------------------------------------------------------------
	// Fresh order
	// -----------------------------------------------------------------------

	/**
	 * Re-read the order bypassing every cache: wc_get_order() would otherwise hand
	 * back the copy this request read before waiting for the lock, and the HPOS
	 * OrderCache is not covered by the classic object cache groups.
	 */
	public static function reload_order( int $order_id, \WC_Order $fallback ): \WC_Order {
		wp_cache_delete( $order_id, 'orders' );
		wp_cache_delete( $order_id, 'order-items' );
		clean_post_cache( $order_id );
		if ( method_exists( '\WC_Data', 'generate_meta_cache_key' ) ) {
			wp_cache_delete( \WC_Data::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
		}
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $order_id );
		}
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$fresh = wc_get_order( $order_id );
		return $fresh instanceof \WC_Order ? $fresh : $fallback;
	}
}
