<?php
/**
 * What a payment is opened with, in one shape; each API client maps it to its own request.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Api\Provider;

defined( 'ABSPATH' ) || exit;

class Payload {

	/** @return array<string,mixed> */
	public static function build( Method $gw, Provider $provider, \WC_Order $order, string $choice ): array {
		$currency = strtoupper( $order->get_currency() );
		$amount   = $provider->minor( (float) $order->get_total(), $currency );
		$number   = (string) $order->get_order_number();
		$offered  = array_values( array_filter( array_map( 'strval', (array) $gw->get_option( 'offered', array() ) ) ) );

		$payload = array(
			'amount'           => $amount,
			'currency'         => $currency,
			'order_number'     => $number,
			/* translators: %s: order number */
			'description'      => self::clip( sprintf( __( 'Order %s', 'catcode-czech-payments-for-woocommerce' ), $number ), 256 ),
			/* translators: %s: order number */
			'label'            => sprintf( __( 'Order %s', 'catcode-czech-payments-for-woocommerce' ), $number ),
			'first_name'       => (string) $order->get_billing_first_name(),
			'last_name'        => (string) $order->get_billing_last_name(),
			'email'            => (string) $order->get_billing_email(),
			'phone'            => self::phone( (string) $order->get_billing_phone(), (string) $order->get_billing_country() ),
			'city'             => (string) $order->get_billing_city(),
			'street'           => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
			'postcode'         => (string) $order->get_billing_postcode(),
			'country'          => strtoupper( (string) $order->get_billing_country() ),
			'lang'             => self::lang(),
			'return_url'       => Endpoints::return_url( $order, 'back' ),
			'return_paid'      => Endpoints::return_url( $order, 'paid' ),
			'return_cancelled' => Endpoints::return_url( $order, 'cancelled' ),
			'return_pending'   => Endpoints::return_url( $order, 'pending' ),
			'notify_url'       => Endpoints::notify_url( $order ),
			'items'            => self::items( $provider, $order, $amount ),
			'choice'           => $choice,
			'offered'          => $offered,
			'category'         => self::category( $order ),
			'delivery'         => self::delivery( $order ),
			'ship_city'        => (string) $order->get_shipping_city(),
			'ship_street'      => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
			'ship_postcode'    => (string) $order->get_shipping_postcode(),
			'ship_country'     => strtoupper( (string) $order->get_shipping_country() ),
		);
		return $payload;
	}

	/** The language of the buyer as two lowercase letters. */
	public static function lang(): string {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : (string) get_locale();
		return strtolower( substr( $locale, 0, 2 ) );
	}

	/**
	 * Phone in international form. Both providers ask for +420… and a number typed
	 * without the prefix is common at Czech and Slovak checkouts.
	 */
	public static function phone( string $phone, string $country ): string {
		$digits = (string) preg_replace( '/[^0-9+]/', '', $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '+' ) ) {
			return $digits;
		}
		if ( 0 === strpos( $digits, '00' ) ) {
			return '+' . substr( $digits, 2 );
		}
		$prefix = array(
			'CZ' => '420',
			'SK' => '421',
		);
		$code   = $prefix[ strtoupper( $country ) ] ?? '';
		if ( '' === $code ) {
			return '';
		}
		if ( 0 === strpos( $digits, $code ) ) {
			return '+' . $digits;
		}
		return '+' . $code . ltrim( $digits, '0' );
	}

	/**
	 * The order lines for the provider. Discounts are already in the line totals. When
	 * the lines do not add up to the total (rounding, plugins), one line carries it all:
	 * the amount of the payment is what counts.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function items( Provider $provider, \WC_Order $order, int $amount ): array {
		$currency = strtoupper( $order->get_currency() );
		$items    = array();
		$sum      = 0;

		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$tax   = is_callable( array( $item, 'get_total_tax' ) ) ? (float) $item->get_total_tax() : 0.0;
			$minor = $provider->minor( (float) $item->get_total() + $tax, $currency );
			if ( $minor < 0 ) {
				// A negative fee used as a discount cannot be a line: one line carries it all.
				$items = array();
				$sum   = -1;
				break;
			}
			$sum    += $minor;
			$items[] = array(
				'type'   => 'ITEM',
				'name'   => self::clip( wp_strip_all_tags( (string) $item->get_name() ), 256 ),
				'amount' => $minor,
				'count'  => max( 1, is_callable( array( $item, 'get_quantity' ) ) ? (int) $item->get_quantity() : 1 ),
			);
		}

		if ( $sum >= 0 ) {
			$shipping = $provider->minor( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), $currency );
			if ( $shipping > 0 ) {
				$sum    += $shipping;
				$items[] = array(
					'type'   => 'DELIVERY',
					'name'   => self::clip( wp_strip_all_tags( (string) $order->get_shipping_method() ), 256 ),
					'amount' => $shipping,
					'count'  => 1,
				);
			}
		}

		if ( $sum === $amount && $items ) {
			return $items;
		}
		return array(
			array(
				'type'   => 'ITEM',
				/* translators: %s: order number */
				'name'   => sprintf( __( 'Order %s', 'catcode-czech-payments-for-woocommerce' ), $order->get_order_number() ),
				'amount' => $amount,
				'count'  => 1,
			),
		);
	}

	/** PHYSICAL_GOODS_ONLY, or OTHER when the basket holds anything else (Comgate). */
	private static function category( \WC_Order $order ): string {
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product || ! $product->needs_shipping() ) {
				return 'OTHER';
			}
		}
		return 'PHYSICAL_GOODS_ONLY';
	}

	/** HOME_DELIVERY, PICKUP or ELECTRONIC_DELIVERY (Comgate). */
	private static function delivery( \WC_Order $order ): string {
		$methods = $order->get_shipping_methods();
		if ( ! $methods ) {
			return 'ELECTRONIC_DELIVERY';
		}
		foreach ( $methods as $method ) {
			if ( 'local_pickup' === $method->get_method_id() ) {
				return 'PICKUP';
			}
		}
		return 'HOME_DELIVERY';
	}

	private static function clip( string $text, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}
}
