<?php
/**
 * GoPay gateway. GoPay keeps the sandbox and production apart, each with its own
 * GoID, ClientID and ClientSecret, so both sets are stored: a payment started in
 * test mode can still be read after the shop has gone live.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Api\GoPay;
use CatCode\CzechPayWC\Api\Provider;

defined( 'ABSPATH' ) || exit;

class GoPayMethod extends Method {

	const ID = 'cc_gopay';

	public function brand(): string {
		return 'GoPay';
	}

	protected function secret_fields(): array {
		return array( 'client_secret', 'test_client_secret' );
	}

	public function credential_fields(): array {
		return array( 'goid', 'client_id', 'client_secret', 'test_goid', 'test_client_id', 'test_client_secret' );
	}

	protected function setup_help(): string {
		return __( 'GoID, ClientID and ClientSecret are in the GoPay merchant account; the sandbox has its own set. GoPay is told the notification address with every payment, so there is nothing to paste into GoPay.', 'catcode-czech-payments-for-woocommerce' );
	}

	protected function refused_hint(): string {
		return __( 'Check the GoID, ClientID and ClientSecret; the sandbox and production have different ones.', 'catcode-czech-payments-for-woocommerce' );
	}

	protected function account_fields(): array {
		$sets = array(
			'testmode'           => array(
				'title'   => __( 'Test mode', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Use the GoPay sandbox with the sandbox credentials below', 'catcode-czech-payments-for-woocommerce' ),
				'default' => 'yes',
			),
			'goid'               => array(
				'title'   => __( 'Live GoID', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'client_id'          => array(
				'title'   => __( 'Live ClientID', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'client_secret'      => array(
				'title'       => __( 'Live ClientSecret', 'catcode-czech-payments-for-woocommerce' ),
				'type'        => 'ccczpay_secret',
				'description' => __( 'Stored encrypted in the database.', 'catcode-czech-payments-for-woocommerce' ),
				'default'     => '',
			),
			'test_goid'          => array(
				'title'   => __( 'Sandbox GoID', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'test_client_id'     => array(
				'title'   => __( 'Sandbox ClientID', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'test_client_secret' => array(
				'title'       => __( 'Sandbox ClientSecret', 'catcode-czech-payments-for-woocommerce' ),
				'type'        => 'ccczpay_secret',
				'description' => __( 'Stored encrypted in the database.', 'catcode-czech-payments-for-woocommerce' ),
				'default'     => '',
			),
		);
		return $sets;
	}

	/**
	 * @param array<string,string> $values Field values.
	 * @return array{0:string,1:string,2:string} GoID, ClientID, ClientSecret.
	 */
	private function credentials( bool $test, array $values ): array {
		$prefix = $test ? 'test_' : '';
		$secret = $prefix . 'client_secret';
		return array(
			trim( '' !== ( $values[ $prefix . 'goid' ] ?? '' ) ? $values[ $prefix . 'goid' ] : (string) $this->get_option( $prefix . 'goid' ) ),
			trim( '' !== ( $values[ $prefix . 'client_id' ] ?? '' ) ? $values[ $prefix . 'client_id' ] : (string) $this->get_option( $prefix . 'client_id' ) ),
			'' !== ( $values[ $secret ] ?? '' ) ? $values[ $secret ] : $this->plain_option( $secret ),
		);
	}

	public function has_credentials( bool $test, array $values = array() ): bool {
		list( $goid, $client_id, $secret ) = $this->credentials( $test, $values );
		return '' !== $goid && '' !== $client_id && '' !== $secret;
	}

	public function provider_for( bool $test, array $values = array() ): Provider {
		list( $goid, $client_id, $secret ) = $this->credentials( $test, $values );
		return new GoPay( $client_id, $secret, $goid, $test );
	}

	protected function offer_options(): array {
		return array(
			'PAYMENT_CARD' => __( 'Payment card', 'catcode-czech-payments-for-woocommerce' ),
			'BANK_ACCOUNT' => __( 'Bank transfer and QR payment', 'catcode-czech-payments-for-woocommerce' ),
			'APPLE_PAY'    => 'Apple Pay',
			'GPAY'         => 'Google Pay',
			'CLICK_TO_PAY' => 'Click to Pay',
			'PAYPAL'       => 'PayPal',
			'TWISTO'       => 'Twisto',
			'SKIPPAY'      => 'Skip Pay',
		);
	}

	public function notification_address(): string {
		return Endpoints::webhook_url( 'gopay' );
	}

}
