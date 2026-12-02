<?php
/**
 * Plugin Name: CatCode Czech Payments for WooCommerce
 * Plugin URI: https://catcode.com.ua/modules/catcode-czech-payments-for-woocommerce/
 * Description: GoPay and Comgate for WooCommerce, for shops in the Czech Republic and Slovakia: cards, Apple Pay, Google Pay, bank buttons and QR payments. Orders are confirmed by the payment provider's API, with block checkout and HPOS.
 * Version: 1.0.7
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: CatCode
 * Author URI: https://catcode.com.ua
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: catcode-czech-payments-for-woocommerce
 * Domain Path: /languages
 * WC requires at least: 7.0
 * WC tested up to: 11.2
 *
 * @package CatCodeCzechPayWC
 */

defined( 'ABSPATH' ) || exit;

// The copy from wordpress.org and the one from catcode.com.ua share their class
// names. When both are active, the one that loads second steps aside with a
// notice instead of a fatal "cannot redeclare" error.
if ( defined( 'CCCZPAY_FILE' ) ) {
	if ( CCCZPAY_FILE !== __FILE__ ) {
		add_action(
			'admin_notices',
			static function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Two copies of the Czech Payments plugin by CatCode are active. Keep one of them: deactivate the other copy on the Plugins screen.', 'catcode-czech-payments-for-woocommerce' ) . '</p></div>';
			}
		);
	}
	return;
}


define( 'CCCZPAY_VERSION', '1.0.7' );
define( 'CCCZPAY_FILE', __FILE__ );
define( 'CCCZPAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'CCCZPAY_URL', plugin_dir_url( __FILE__ ) );
define( 'CCCZPAY_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'CatCode\\CzechPayWC\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$path = CCCZPAY_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);


register_activation_hook( __FILE__, array( '\\CatCode\\CzechPayWC\\Core\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\\CatCode\\CzechPayWC\\Core\\Installer', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);


add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Czech Payments by CatCode needs WooCommerce to be installed and active.', 'catcode-czech-payments-for-woocommerce' ) . '</p></div>';
				}
			);
			return;
		}
		\CatCode\CzechPayWC\Core\Plugin::instance()->boot();
	}
);
