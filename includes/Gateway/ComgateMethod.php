<?php
/**
 * Comgate gateway. One connection (merchant + secret) for live and test: test mode
 * only adds test=true to the payment. The address for the background result is a
 * setting of the connection in the Client Portal, not of the payment.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Gateway;

use CatCode\CzechPayWC\Api\Comgate;
use CatCode\CzechPayWC\Api\Provider;

defined( 'ABSPATH' ) || exit;

class ComgateMethod extends Method {

	const ID = 'cc_comgate';


	public function brand(): string {
		return 'Comgate';
	}

	protected function secret_fields(): array {
		return array( 'secret' );
	}

	public function credential_fields(): array {
		return array( 'merchant', 'secret' );
	}

	protected function setup_help(): string {
		return sprintf(
			/* translators: %s: notification address */
			__( 'In the Comgate Client Portal: Integration → E-shop settings → your shop → E-shop connection. Take the identifier and the password from there, add the IP address of this server to the allowed list, and paste this address as the URL for the background payment result:<br><code>%s</code>', 'catcode-czech-payments-for-woocommerce' ),
			esc_html( $this->notification_address() )
		);
	}

	protected function refused_hint(): string {
		return __( 'Check the shop identifier and the password, and that the IP address of this server is on the allowed list of the connection in the Client Portal.', 'catcode-czech-payments-for-woocommerce' );
	}

	protected function account_fields(): array {
		return array(
			'testmode' => array(
				'title'       => __( 'Test mode', 'catcode-czech-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Create test payments, no real money moves', 'catcode-czech-payments-for-woocommerce' ),
				'default'     => 'yes',
				'description' => __( 'Uses the same shop identifier and password as live payments.', 'catcode-czech-payments-for-woocommerce' ),
			),
			'merchant' => array(
				'title'   => __( 'Shop identifier', 'catcode-czech-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'secret'   => array(
				'title'       => __( 'Password', 'catcode-czech-payments-for-woocommerce' ),
				'type'        => 'ccczpay_secret',
				'description' => __( 'Stored encrypted in the database. It also verifies the notifications from Comgate.', 'catcode-czech-payments-for-woocommerce' ),
				'default'     => '',
			),
		);
	}

	/**
	 * @param array<string,string> $values Field values.
	 * @return array{0:string,1:string} Identifier, password.
	 */
	private function credentials( array $values ): array {
		return array(
			trim( '' !== ( $values['merchant'] ?? '' ) ? $values['merchant'] : (string) $this->get_option( 'merchant' ) ),
			'' !== ( $values['secret'] ?? '' ) ? $values['secret'] : $this->plain_option( 'secret' ),
		);
	}

	public function has_credentials( bool $test, array $values = array() ): bool {
		unset( $test );
		list( $merchant, $secret ) = $this->credentials( $values );
		return '' !== $merchant && '' !== $secret;
	}

	public function provider_for( bool $test, array $values = array() ): Provider {
		list( $merchant, $secret ) = $this->credentials( $values );
		return new Comgate( $merchant, $secret, $test );
	}

	/** The password the notifications are sent with. */
	public function push_secret(): string {
		return $this->plain_option( 'secret' );
	}

	protected function offer_options(): array {
		return array(
			'CARD_ALL'           => __( 'Payment card', 'catcode-czech-payments-for-woocommerce' ),
			'BANK_ONLY'          => __( 'Bank buttons', 'catcode-czech-payments-for-woocommerce' ),
			'APPLEPAY_REDIRECT'  => 'Apple Pay',
			'GOOGLEPAY_REDIRECT' => 'Google Pay',
			'LATER_ALL'          => __( 'Pay later', 'catcode-czech-payments-for-woocommerce' ),
			'LOAN_ALL'           => __( 'Instalment purchase', 'catcode-czech-payments-for-woocommerce' ),
			'PART_ALL'           => __( 'Pay in thirds', 'catcode-czech-payments-for-woocommerce' ),
		);
	}

	public function notification_address(): string {
		return Endpoints::webhook_url( 'comgate' );
	}

}
