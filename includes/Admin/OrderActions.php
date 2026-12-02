<?php
/**
 * Order screen: "Re-check the payment" in the order actions box.
 *
 * The re-check asks the provider about the attempts of the order and applies the
 * answer: the manual cure for an order that stayed "pending payment" although the
 * buyer paid.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Admin;

use CatCode\CzechPayWC\Gateway\Attempts;
use CatCode\CzechPayWC\Gateway\Settlement;

defined( 'ABSPATH' ) || exit;

class OrderActions {

	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_ccczpay_sync', array( $this, 'sync' ) );
	}

	/** Name of the provider of the newest attempt. */
	private static function brand( \WC_Order $order ): string {
		$ids = array_keys( Attempts::all( $order ) );
		$gw  = $ids ? Attempts::gateway_of( $order, (string) end( $ids ) ) : null;
		return $gw ? $gw->brand() : '';
	}

	/**
	 * @param array<string,string> $actions Order actions.
	 * @param \WC_Order|null        $order   The order (WooCommerce 8.0+ passes it).
	 * @return array<string,string>
	 */
	public function actions( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			global $theorder;
			$order = $theorder instanceof \WC_Order ? $theorder : null;
		}
		if ( is_array( $actions ) && $order instanceof \WC_Order && Attempts::all( $order ) ) {
			$brand = self::brand( $order );
			/* translators: %s: payment provider */
			$actions['ccczpay_sync'] = sprintf( __( 'Re-check the %s payment', 'catcode-czech-payments-for-woocommerce' ), $brand );
		}
		return $actions;
	}

	/** A result of Settlement::sync() in words. */
	public static function state_label( string $state ): string {
		$labels = array(
			'paid'    => __( 'paid', 'catcode-czech-payments-for-woocommerce' ),
			'held'    => __( 'on hold, see the order notes', 'catcode-czech-payments-for-woocommerce' ),
			'waiting' => __( 'the money is on its way', 'catcode-czech-payments-for-woocommerce' ),
			'created' => __( 'nobody has tried to pay yet', 'catcode-czech-payments-for-woocommerce' ),
			'pending' => __( 'not paid yet', 'catcode-czech-payments-for-woocommerce' ),
			'failed'  => __( 'not completed', 'catcode-czech-payments-for-woocommerce' ),
			'none'    => __( 'nothing new', 'catcode-czech-payments-for-woocommerce' ),
			'error'   => __( 'the provider could not be asked (see WooCommerce → Status → Logs, source cc-czpay)', 'catcode-czech-payments-for-woocommerce' ),
		);
		return $labels[ $state ] ?? $state;
	}

	public function sync( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$brand = self::brand( $order );
		$state = Settlement::sync( $order, 'admin' );
		$order = Settlement::reload_order( $order->get_id(), $order );
		$order->add_order_note(
			sprintf(
				/* translators: 1: payment provider, 2: result of the check */
				__( '%1$s: payment re-checked — %2$s.', 'catcode-czech-payments-for-woocommerce' ),
				$brand,
				self::state_label( $state )
			)
		);
	}

}
