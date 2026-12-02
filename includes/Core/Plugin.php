<?php
/**
 * Plugin bootstrap / wiring.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Core;

use CatCode\CzechPayWC\Admin\Ajax;
use CatCode\CzechPayWC\Admin\Notice;
use CatCode\CzechPayWC\Admin\OrderActions;
use CatCode\CzechPayWC\Gateway\Blocks;
use CatCode\CzechPayWC\Gateway\ComgateMethod;
use CatCode\CzechPayWC\Gateway\Endpoints;
use CatCode\CzechPayWC\Gateway\GoPayMethod;
use CatCode\CzechPayWC\Gateway\Method;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateways' ) );
		add_filter( 'plugin_action_links_' . CCCZPAY_BASENAME, array( $this, 'action_links' ) );

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				if ( class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
					$registry->register( new Blocks( GoPayMethod::ID ) );
					$registry->register( new Blocks( ComgateMethod::ID ) );
				}
			}
		);

		( new Endpoints() )->register();
		( new OrderActions() )->register();


		if ( is_admin() ) {
			( new Ajax() )->register();
			( new Notice() )->register();
			add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		}
	}

	public function admin_assets() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the screen to load assets on.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the screen to load assets on.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! in_array( $section, array( GoPayMethod::ID, ComgateMethod::ID ), true ) && 'cc-czpay-journal' !== $page ) {
			return;
		}
		wp_enqueue_style( 'ccczpay-admin', CCCZPAY_URL . 'assets/css/admin.css', array(), CCCZPAY_VERSION );
		wp_enqueue_script( 'ccczpay-admin', CCCZPAY_URL . 'assets/js/admin.js', array(), CCCZPAY_VERSION, true );

		$gw = self::gateway( $section );
		wp_localize_script(
			'ccczpay-admin',
			'catcodeCzPayAdmin',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'catcode_czpay_admin' ),
				'gateway'   => $section,
				'fields'    => $gw ? $gw->credential_fields() : array(),
				'prefix'    => 'woocommerce_' . $section . '_',
				'modeField' => 'woocommerce_' . $section . '_testmode',
				'i18n'      => array(
					'checking' => __( 'Checking…', 'catcode-czech-payments-for-woocommerce' ),
					'email'    => __( 'Enter an e-mail address — the key is sent there.', 'catcode-czech-payments-for-woocommerce' ),
					'network'  => __( 'Network error — please try again.', 'catcode-czech-payments-for-woocommerce' ),
				),
			)
		);
	}

	public function register_gateways( array $gateways ): array {
		$gateways[] = GoPayMethod::class;
		$gateways[] = ComgateMethod::class;
		return $gateways;
	}

	public function action_links( array $links ): array {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . GoPayMethod::ID );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'catcode-czech-payments-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public static function gateway( string $id ): ?Method {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gw       = $gateways[ $id ] ?? null;
		return $gw instanceof Method ? $gw : null;
	}

	/** @return array<int,Method> Both gateways of this plugin. */
	public static function gateways(): array {
		return array_values(
			array_filter(
				array( self::gateway( GoPayMethod::ID ), self::gateway( ComgateMethod::ID ) )
			)
		);
	}
}
