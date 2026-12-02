<?php
/**
 * The single admin notice this plugin is allowed to show.
 *
 * It appears only after a provider has actually worked (a payment or a successful
 * connection check), never right after activation. Dismissed once = gone for good,
 * per user.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Admin;

use CatCode\CzechPayWC\Gateway\GoPayMethod;

defined( 'ABSPATH' ) || exit;

class Notice {

	const OPTION_SUCCESS = 'catcode_czpay_first_success';

	const META_DISMISSED = 'catcode_czpay_notice_dismissed';

	/** Where a review can be left. */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/catcode-czech-payments-for-woocommerce/reviews/';

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_catcode_czpay_dismiss_notice', array( $this, 'dismiss' ) );
	}

	public static function mark_success(): void {
		if ( (int) get_option( self::OPTION_SUCCESS, 0 ) > 0 ) {
			return;
		}
		update_option( self::OPTION_SUCCESS, time(), false );
	}

	private function should_show(): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		if ( (int) get_option( self::OPTION_SUCCESS, 0 ) <= 0 ) {
			return false;
		}
		return ! get_user_meta( get_current_user_id(), self::META_DISMISSED, true );
	}

	public function assets(): void {
		if ( ! $this->should_show() ) {
			return;
		}
		wp_enqueue_script( 'ccczpay-notice', CCCZPAY_URL . 'assets/js/notice.js', array(), CCCZPAY_VERSION, true );
		wp_localize_script(
			'ccczpay-notice',
			'catcodeCzPayNotice',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'catcode_czpay_notice' ),
			)
		);
	}

	public function render(): void {
		if ( ! $this->should_show() ) {
			return;
		}
		$review = self::REVIEW_URL;
		?>
		<div class="notice notice-info is-dismissible catcode-czpay-notice">
			<p>
				<strong><?php esc_html_e( 'Czech Payments is connected and working.', 'catcode-czech-payments-for-woocommerce' ); ?></strong>
					<?php esc_html_e( 'If it works well for you, a short review helps us keep improving it.', 'catcode-czech-payments-for-woocommerce' ); ?>
				<a class="button button-small" href="<?php echo esc_url( $review ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'catcode-czech-payments-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	public function dismiss(): void {
		check_ajax_referer( 'catcode_czpay_notice', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array(), 403 );
		}
		update_user_meta( get_current_user_id(), self::META_DISMISSED, 1 );
		wp_send_json_success();
	}
}
