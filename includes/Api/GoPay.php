<?php
/**
 * GoPay REST API client (doc.gopay.com).
 *
 * OAuth2 client credentials: the token lives 30 minutes and is kept in a transient,
 * encrypted like every other secret here. A token GoPay no longer accepts is thrown
 * away and asked for once more.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Api;

use CatCode\CzechPayWC\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class GoPay extends Provider {

	const LIVE_URL = 'https://gate.gopay.cz/api';

	const TEST_URL = 'https://gw.sandbox.gopay.com/api';

	/** Enumeration "Currency" of the API reference. */
	const CURRENCIES = array( 'CZK', 'EUR', 'PLN', 'USD', 'GBP', 'HUF', 'RON' );

	/** Enumeration "Lang" of the API reference. */
	const LANGS = array( 'CS', 'SK', 'EN', 'DE', 'RU', 'FR', 'HU', 'PL', 'RO', 'BG', 'HR', 'IT', 'ES', 'UK', 'ET', 'LT', 'LV', 'SL', 'PT' );

	/** payer.contact.country_code is ISO 3166-1 alpha-3; the field is optional, so unknown countries are simply not sent. */
	const COUNTRY3 = array(
		'AT' => 'AUT',
		'BE' => 'BEL',
		'BG' => 'BGR',
		'CA' => 'CAN',
		'CH' => 'CHE',
		'CY' => 'CYP',
		'CZ' => 'CZE',
		'DE' => 'DEU',
		'DK' => 'DNK',
		'EE' => 'EST',
		'ES' => 'ESP',
		'FI' => 'FIN',
		'FR' => 'FRA',
		'GB' => 'GBR',
		'GR' => 'GRC',
		'HR' => 'HRV',
		'HU' => 'HUN',
		'IE' => 'IRL',
		'IT' => 'ITA',
		'LT' => 'LTU',
		'LU' => 'LUX',
		'LV' => 'LVA',
		'MT' => 'MLT',
		'NL' => 'NLD',
		'NO' => 'NOR',
		'PL' => 'POL',
		'PT' => 'PRT',
		'RO' => 'ROU',
		'SE' => 'SWE',
		'SI' => 'SVN',
		'SK' => 'SVK',
		'UA' => 'UKR',
		'US' => 'USA',
	);

	/** @var string */
	private $client_id;

	/** @var string */
	private $client_secret;

	/** @var string */
	private $goid;

	/** @var string */
	private $base;

	public function __construct( string $client_id, string $client_secret, string $goid, bool $test ) {
		$this->client_id     = $client_id;
		$this->client_secret = $client_secret;
		$this->goid          = $goid;
		$this->test          = $test;
		$this->base          = $test ? self::TEST_URL : self::LIVE_URL;
	}

	public function brand(): string {
		return 'GoPay';
	}

	public function currencies(): array {
		return self::CURRENCIES;
	}


	/** GoPay has no call that closes an open payment. */
	public function can_close(): bool {
		return false;
	}

	public function close( string $id ): array {
		unset( $id );
		return array(
			'ok'    => false,
			'code'  => 0,
			'error' => 'not supported',
		);
	}

	public function create( array $p ): array {
		$contact = array_filter(
			array(
				'first_name'   => (string) $p['first_name'],
				'last_name'    => (string) $p['last_name'],
				'email'        => (string) $p['email'],
				'phone_number' => (string) $p['phone'],
				'city'         => (string) $p['city'],
				'street'       => (string) $p['street'],
				'postal_code'  => (string) $p['postcode'],
				'country_code' => self::COUNTRY3[ $p['country'] ] ?? '',
			),
			'strlen'
		);

		$payer = array( 'contact' => $contact );

		$choice = (string) $p['choice'];
		if ( '' !== $choice ) {
			// One instrument alone opens the gateway directly on it. One bank alone, with
			// BANK_ACCOUNT as the only instrument, goes straight to that bank.
			$parts                                 = explode( ':', $choice, 2 );
			$payer['allowed_payment_instruments'] = array( $parts[0] );
			if ( isset( $parts[1] ) && '' !== $parts[1] ) {
				$payer['allowed_swifts'] = array( $parts[1] );
			}
		} elseif ( ! empty( $p['offered'] ) ) {
			$payer['allowed_payment_instruments'] = array_values( (array) $p['offered'] );
		}

		$lang = strtoupper( (string) $p['lang'] );
		$body = array(
			'amount'            => (int) $p['amount'],
			'currency'          => (string) $p['currency'],
			'order_number'      => (string) $p['order_number'],
			'order_description' => (string) $p['description'],
			'payer'             => $payer,
			'target'            => array(
				'type' => 'ACCOUNT',
				'goid' => (int) $this->goid,
			),
			'callback'          => array(
				'return_url'       => (string) $p['return_url'],
				'notification_url' => (string) $p['notify_url'],
			),
			'lang'              => in_array( $lang, self::LANGS, true ) ? $lang : 'EN',
		);
		if ( ! empty( $p['items'] ) ) {
			$body['items'] = array_values( (array) $p['items'] );
		}

		$resp = $this->call( 'POST', '/payments/payment', wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'application/json' );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		$ok   = self::http_ok( $resp ) && ! empty( $data['id'] ) && ! empty( $data['gw_url'] );

		return array(
			'ok'    => $ok,
			'id'    => $ok ? (string) $data['id'] : '',
			'url'   => $ok ? (string) $data['gw_url'] : '',
			'code'  => (int) $resp['code'],
			'error' => $ok ? '' : self::error_text( $resp ),
		);
	}

	public function read( string $id ): array {
		$resp = $this->call( 'GET', '/payments/payment/' . rawurlencode( $id ) );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		if ( ! self::http_ok( $resp ) || ! isset( $data['state'] ) ) {
			return array(
				'ok'    => false,
				'code'  => (int) $resp['code'],
				'error' => self::error_text( $resp ),
			);
		}
		return array(
			'ok'       => true,
			'code'     => (int) $resp['code'],
			'error'    => '',
			'state'    => self::state( (string) $data['state'], (string) ( $data['payment_instrument'] ?? '' ) ),
			'amount'   => isset( $data['amount'] ) ? (int) $data['amount'] : 0,
			'currency' => strtoupper( (string) ( $data['currency'] ?? '' ) ),
			'test'     => null,
			'method'   => isset( $data['payment_instrument'] ) ? sanitize_text_field( (string) $data['payment_instrument'] ) : '',
			'reason'   => isset( $data['sub_state'] ) ? self::reason( sanitize_text_field( (string) $data['sub_state'] ) ) : '',
		);
	}

	/**
	 * Enumeration "Substate" of the API reference, in words, with the code kept for
	 * GoPay support: "3-D Secure verification failed, _5017".
	 */
	public static function reason( string $sub ): string {
		$groups = array(
			'limit'    => array( '_5002', '_5021' ),
			'issuer'   => array( '_5003', '_5012', '_5022', '_5031' ),
			'declined' => array( '_5004', '_5010', '_5011', '_5014', '_5036' ),
			'number'   => array( '_5013' ),
			'blocked'  => array( '_5005', '_5039' ),
			'funds'    => array( '_5006' ),
			'expired'  => array( '_5007' ),
			'cvv'      => array( '_5008' ),
			'3ds'      => array( '_5009', '_5015', '_5017', '_5018', '_5019', '_6502', '_6504' ),
			'allowed'  => array( '_5016', '_5027', '_5028' ),
			'region'   => array( '_5035' ),
			'buyer'    => array( '_5037', '_5043' ),
			'transfer' => array( '_3003', '_5042' ),
			'partial'  => array( '_5046' ),
			'psd2'     => array( '_5048', '_5049', '_5050' ),
		);
		$group = '';
		foreach ( $groups as $name => $codes ) {
			if ( in_array( $sub, $codes, true ) ) {
				$group = $name;
				break;
			}
		}
		switch ( $group ) {
			case 'limit':
				$text = __( 'the card limit was reached', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'issuer':
				$text = __( 'a technical problem at the card issuer', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'declined':
				$text = __( 'declined by the card issuer', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'number':
				$text = __( 'wrong card number', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'blocked':
				$text = __( 'the card is blocked', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'funds':
				$text = __( 'insufficient funds', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'expired':
				$text = __( 'the card has expired', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'cvv':
				$text = __( 'wrong CVV/CVC code', 'catcode-czech-payments-for-woocommerce' );
				break;
			case '3ds':
				$text = __( '3-D Secure verification failed', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'allowed':
				$text = __( 'the card cannot be used for this payment', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'region':
				$text = __( 'cards from this region are not accepted', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'buyer':
				$text = __( 'cancelled by the buyer', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'transfer':
				$text = __( 'the bank transfer was not completed', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'partial':
				$text = __( 'not paid in full', 'catcode-czech-payments-for-woocommerce' );
				break;
			case 'psd2':
				$text = __( 'the bank consent (PSD2) was not given or was declined', 'catcode-czech-payments-for-woocommerce' );
				break;
			default:
				return $sub;
		}
		return $text . ', ' . $sub;
	}

	/**
	 * Enumeration "State" of the API reference.
	 *
	 * PAYMENT_METHOD_CHOSEN means "the money is on its way" only for transfers. With a
	 * card or a card wallet the result follows within minutes, so it stays an open
	 * payment: the order is not put on hold and the buyer can pay again from it.
	 */
	public static function state( string $state, string $instrument = '' ): string {
		if ( 'PAYMENT_METHOD_CHOSEN' === strtoupper( $state ) && in_array( strtoupper( $instrument ), array( 'PAYMENT_CARD', 'GPAY', 'APPLE_PAY', 'CLICK_TO_PAY' ), true ) ) {
			return 'pending';
		}
		$map = array(
			'CREATED'               => 'created',
			'PAYMENT_METHOD_CHOSEN' => 'waiting',
			'AUTHORIZED'            => 'authorized',
			'PAID'                  => 'paid',
			'PARTIALLY_REFUNDED'    => 'partially_refunded',
			'REFUNDED'              => 'refunded',
			'CANCELED'              => 'cancelled',
			'TIMEOUTED'             => 'cancelled',
		);
		return $map[ strtoupper( $state ) ] ?? 'pending';
	}


	public function methods( string $currency, string $country, string $lang, int $timeout = self::SHORT_TIMEOUT ): array {
		unset( $country ); // GoPay lists per shop and currency.
		$resp = $this->call( 'GET', '/eshops/eshop/' . rawurlencode( $this->goid ) . '/payment-instruments/' . rawurlencode( $currency ), null, '', $timeout );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		if ( ! self::http_ok( $resp ) || ! isset( $data['enabledPaymentInstruments'] ) || ! is_array( $data['enabledPaymentInstruments'] ) ) {
			return array(
				'ok'      => false,
				'methods' => array(),
				'code'    => (int) $resp['code'],
				'error'   => self::error_text( $resp ),
			);
		}

		$methods = array();
		foreach ( $data['enabledPaymentInstruments'] as $row ) {
			if ( ! is_array( $row ) || empty( $row['paymentInstrument'] ) ) {
				continue;
			}
			$instrument = (string) $row['paymentInstrument'];
			$swifts     = isset( $row['enabledSwifts'] ) && is_array( $row['enabledSwifts'] ) ? $row['enabledSwifts'] : array();
			if ( 'BANK_ACCOUNT' === $instrument && $swifts ) {
				foreach ( $swifts as $swift ) {
					if ( is_array( $swift ) && ! empty( $swift['swift'] ) ) {
						$methods[] = array(
							'id'    => $instrument . ':' . (string) $swift['swift'],
							'label' => self::pick_label( $swift['label'] ?? '', $lang ),
							'logo'  => (string) ( $swift['image']['normal'] ?? '' ),
						);
					}
				}
				continue;
			}
			$methods[] = array(
				'id'    => $instrument,
				'label' => self::pick_label( $row['label'] ?? '', $lang ),
				'logo'  => (string) ( $row['image']['normal'] ?? '' ),
			);
		}

		return array(
			'ok'      => true,
			'methods' => $methods,
			'code'    => (int) $resp['code'],
			'error'   => '',
		);
	}

	// -----------------------------------------------------------------------
	// Transport
	// -----------------------------------------------------------------------

	/**
	 * @param string|array<string,mixed>|null $body Request body.
	 * @return array{code:int, data:mixed, error:string}
	 */
	private function call( string $method, string $path, $body = null, string $type = '', int $timeout = self::TIMEOUT ): array {
		$token = $this->token( $timeout );
		if ( '' === $token['token'] ) {
			return array(
				'code'  => $token['code'],
				'data'  => $token['data'],
				'error' => $token['error'],
			);
		}

		$resp = $this->send( $method, $path, $token['token'], $body, $type, $timeout );
		if ( 401 === (int) $resp['code'] ) {
			delete_transient( $this->token_key() );
			$token = $this->token( $timeout );
			if ( '' !== $token['token'] ) {
				$resp = $this->send( $method, $path, $token['token'], $body, $type, $timeout );
			}
		}
		return $resp;
	}

	/**
	 * @param string|array<string,mixed>|null $body Request body.
	 * @return array{code:int, data:mixed, error:string}
	 */
	private function send( string $method, string $path, string $token, $body, string $type, int $timeout ): array {
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		);
		if ( '' !== $type ) {
			$headers['Content-Type'] = $type;
		}
		return $this->http( $method, $this->base . $path, $headers, $body, $timeout );
	}

	/** @return array{token:string, code:int, data:mixed, error:string} */
	private function token( int $timeout ): array {
		$key    = $this->token_key();
		$cached = get_transient( $key );
		if ( is_string( $cached ) && '' !== $cached ) {
			$plain = Crypto::decrypt( $cached );
			if ( '' !== $plain ) {
				return array(
					'token' => $plain,
					'code'  => 200,
					'data'  => null,
					'error' => '',
				);
			}
		}

		$resp = $this->http(
			'POST',
			$this->base . '/oauth2/token',
			array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
				'Authorization' => 'Basic ' . base64_encode( $this->client_id . ':' . $this->client_secret ),
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
			array(
				'grant_type' => 'client_credentials',
				'scope'      => 'payment-all',
			),
			$timeout
		);

		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		if ( ! self::http_ok( $resp ) || empty( $data['access_token'] ) ) {
			return array(
				'token' => '',
				'code'  => (int) $resp['code'],
				'data'  => $resp['data'],
				'error' => '' !== $resp['error'] ? $resp['error'] : self::error_text( $resp ),
			);
		}

		$ttl = max( 60, ( isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 1800 ) - 120 );
		set_transient( $key, Crypto::encrypt( (string) $data['access_token'] ), $ttl );

		return array(
			'token' => (string) $data['access_token'],
			'code'  => (int) $resp['code'],
			'data'  => null,
			'error' => '',
		);
	}

	private function token_key(): string {
		return 'ccczpay_gp_' . substr( md5( $this->client_id . '|' . ( $this->test ? 't' : 'l' ) ), 0, 16 );
	}

	/** @param array{code:int, data:mixed, error:string} $resp Result of a call. */
	private static function http_ok( array $resp ): bool {
		return $resp['code'] >= 200 && $resp['code'] < 300;
	}

	/**
	 * The first error GoPay names: {errors: [{field, message, description, error_name, error_code}]}.
	 *
	 * @param array{code:int, data:mixed, error:string} $resp Result of a call.
	 */
	public static function error_text( array $resp ): string {
		if ( '' !== (string) $resp['error'] ) {
			return (string) $resp['error'];
		}
		$data = $resp['data'];
		if ( is_array( $data ) && isset( $data['errors'][0] ) && is_array( $data['errors'][0] ) ) {
			$err  = $data['errors'][0];
			$name = (string) ( $err['error_name'] ?? ( $err['error_code'] ?? '' ) );
			$text = (string) ( $err['message'] ?? ( $err['description'] ?? '' ) );
			if ( isset( $err['field'] ) && '' !== (string) $err['field'] ) {
				$text = (string) $err['field'] . ': ' . $text;
			}
			return trim( $text . ( '' !== $name ? ' (' . $name . ')' : '' ) );
		}
		if ( is_array( $data ) && isset( $data['error_description'] ) ) {
			return (string) $data['error_description'];
		}
		if ( is_array( $data ) && isset( $data['error'] ) ) {
			return (string) $data['error'];
		}
		return 'HTTP ' . (int) $resp['code'];
	}
}
