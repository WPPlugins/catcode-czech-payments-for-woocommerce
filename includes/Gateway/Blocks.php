<?php
/**
 * WooCommerce Blocks (block checkout) integration, one instance per gateway.
 *
 * The buyer pays on the page of the provider, so the block needs a label and the
 * description; process_payment() returns the redirect the block checkout follows.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use CatCode\CzechPayWC\Core\Plugin;

defined( 'ABSPATH' ) || exit;

final class Blocks extends AbstractPaymentMethodType {

	/** @var Method|null */
	private $gateway;

	public function __construct( string $gateway_id ) {
		$this->name = $gateway_id;
	}

	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . $this->name . '_settings', array() );
		$this->gateway  = Plugin::gateway( $this->name );
	}

	public function is_active() {
		return $this->gateway ? $this->gateway->is_available() : false;
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'ccczpay-blocks',
			CCCZPAY_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CCCZPAY_VERSION,
			true
		);
		return array( 'ccczpay-blocks' );
	}

	public function get_payment_method_data() {
		$data = array(
			'title'       => $this->gateway ? $this->gateway->title : '',
			'description' => $this->gateway ? $this->gateway->description : '',
			'supports'    => array( 'products' ),
		);
		return $data;
	}
}
