<?php
/**
 * Admin AJAX for the settings screens. Every handler checks the nonce and the
 * manage_woocommerce capability first.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Admin;

use CatCode\CzechPayWC\Core\Plugin;

defined( 'ABSPATH' ) || exit;

class Ajax {

	public function register(): void {
		add_action( 'wp_ajax_catcode_czpay_check', array( $this, 'check' ) );
	}

	private function guard(): void {
		check_ajax_referer( 'catcode_czpay_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'catcode-czech-payments-for-woocommerce' ) ), 403 );
		}
	}

	/**
	 * Checks the mode and credentials on the form (even before saving); empty fields
	 * fall back to the saved ones.
	 */
	public function check(): void {
		$this->guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() ran first.
		$id = isset( $_POST['gateway'] ) ? sanitize_key( wp_unslash( $_POST['gateway'] ) ) : '';
		$gw = Plugin::gateway( $id );
		if ( ! $gw ) {
			wp_send_json_error( array( 'message' => __( 'The gateway is not available.', 'catcode-czech-payments-for-woocommerce' ) ) );
		}
		// The values are used exactly as typed, minus whitespace and control characters:
		// sanitize_text_field() would drop "%xx" sequences and change a secret. They only
		// ever go into the Authorization header of the request to the provider.
		$values = array();
		foreach ( $gw->credential_fields() as $name ) {
			$values[ $name ] = isset( $_POST[ $name ] ) ? (string) preg_replace( '/[\x00-\x20\x7F]+/', '', (string) wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above.
		}
		$test = ! isset( $_POST['test'] ) || '0' !== sanitize_text_field( wp_unslash( $_POST['test'] ) );
		// phpcs:enable
		$result = $gw->check_connection( $test, $values );
		$data   = array(
			'message' => $result['message'],
			'lines'   => $result['lines'],
		);
		if ( $result['ok'] ) {
			Notice::mark_success();
			wp_send_json_success( $data );
		}
		wp_send_json_error( $data );
	}

}
