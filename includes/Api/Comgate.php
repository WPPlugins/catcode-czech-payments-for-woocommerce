<?php
/**
 * Comgate REST API 2.0 client (apidoc.comgate.cz → REST API).
 *
 * One host for live and test: a test payment is an ordinary call with test=true.
 * Calls succeed only from addresses on the allowed-IP list of the connection in the
 * Comgate Client Portal.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Api;

defined( 'ABSPATH' ) || exit;

class Comgate extends Provider {

	const BASE_URL = 'https://payments.comgate.cz/v2.0';

	/** Currencies of the "methods" call; HRK is still in the "create" list, but Croatia has had the euro since 2023. */
	const CURRENCIES = array( 'CZK', 'EUR', 'PLN', 'HUF', 'USD', 'GBP', 'RON', 'NOK', 'SEK' );

	/** Allowed values of `country`. */
	const COUNTRIES = array( 'AT', 'BE', 'CY', 'CZ', 'DE', 'EE', 'EL', 'ES', 'FI', 'FR', 'GB', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SI', 'SK', 'SE', 'US' );

	/** Default allowed values of `lang`. */
	const LANGS = array( 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'it', 'lt', 'lv', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sl', 'sk', 'sv', 'uk', 'vi' );

	/** Lowest and highest price, in cents, from the description of `price`. */
	const LIMITS = array(
		'CZK' => array( 100, 100000000 ),
		'EUR' => array( 10, 4000000 ),
		'PLN' => array( 100, 17000000 ),
		'HUF' => array( 10000, 1250000000 ),
		'USD' => array( 100, 4500000 ),
		'GBP' => array( 100, 3500000 ),
		'RON' => array( 500, 19000000 ),
		'NOK' => array( 50, 40000000 ),
		'SEK' => array( 50, 39000000 ),
	);

	/** @var string */
	private $merchant;

	/** @var string */
	private $secret;

	public function __construct( string $merchant, string $secret, bool $test ) {
		$this->merchant = $merchant;
		$this->secret   = $secret;
		$this->test     = $test;
	}

	public function brand(): string {
		return 'Comgate';
	}

	public function currencies(): array {
		return self::CURRENCIES;
	}

	public function limits( string $currency ): array {
		if ( ! isset( self::LIMITS[ $currency ] ) ) {
			return array();
		}
		return array(
			'min' => self::LIMITS[ $currency ][0],
			'max' => self::LIMITS[ $currency ][1],
		);
	}

	/** HUF cannot carry decimals: "the price must always end with 00". */
	public function minor( float $total, string $currency ): int {
		if ( 'HUF' === $currency ) {
			return (int) round( $total ) * 100;
		}
		return (int) round( $total * 100 );
	}

	public function can_close(): bool {
		return true;
	}

	public function create( array $p ): array {
		$body = array(
			'test'    => $this->test,
			'country' => in_array( $p['country'], self::COUNTRIES, true ) ? (string) $p['country'] : 'ALL',
			'price'   => (int) $p['amount'],
			'curr'    => (string) $p['currency'],
			// "Short description of the product (1-16 characters)".
			'label'   => function_exists( 'mb_substr' ) ? mb_substr( (string) $p['label'], 0, 16 ) : substr( (string) $p['label'], 0, 16 ),
			'refId'   => (string) $p['order_number'],
			'method'  => self::method_expression( $p ),
			'email'   => (string) $p['email'],
			// Required by the API, while a checkout may not ask for a name.
			'fullName' => '' !== trim( $p['first_name'] . ' ' . $p['last_name'] ) ? trim( $p['first_name'] . ' ' . $p['last_name'] ) : (string) $p['email'],
			'lang'    => in_array( $p['lang'], self::LANGS, true ) ? (string) $p['lang'] : 'en',
		);

		$optional = array(
			'phone'               => (string) $p['phone'],
			'billingAddrCity'     => (string) $p['city'],
			'billingAddrStreet'   => (string) $p['street'],
			'billingAddrPostalCode' => (string) $p['postcode'],
			'billingAddrCountry'  => (string) $p['country'],
			'url_paid'            => (string) $p['return_paid'],
			'url_cancelled'       => (string) $p['return_cancelled'],
			'url_pending'         => (string) $p['return_pending'],
			'category'            => (string) $p['category'],
			'delivery'            => (string) $p['delivery'],
		);
		foreach ( $optional as $key => $value ) {
			if ( '' !== $value ) {
				$body[ $key ] = $value;
			}
		}
		if ( 'HOME_DELIVERY' === $p['delivery'] ) {
			$delivery = array(
				'homeDeliveryCity'       => (string) $p['ship_city'],
				'homeDeliveryStreet'     => (string) $p['ship_street'],
				'homeDeliveryPostalCode' => (string) $p['ship_postcode'],
				'homeDeliveryCountry'    => (string) $p['ship_country'],
			);
			foreach ( $delivery as $key => $value ) {
				if ( '' !== $value ) {
					$body[ $key ] = $value;
				}
			}
		}

		$resp = $this->call( 'POST', '/payment.json', $body );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		$ok   = self::answered_ok( $resp ) && ! empty( $data['transId'] ) && ! empty( $data['redirect'] );

		return array(
			'ok'    => $ok,
			'id'    => $ok ? (string) $data['transId'] : '',
			// Kept exactly as returned: "Any alteration … may result in the payment gateway not functioning correctly."
			'url'   => $ok ? (string) $data['redirect'] : '',
			'code'  => (int) $resp['code'],
			'error' => $ok ? '' : self::error_text( $resp ),
		);
	}

	/**
	 * The `method` parameter: the method chosen at checkout, else the merchant's groups
	 * joined with "+" (method arithmetic), else everything.
	 *
	 * @param array<string,mixed> $p Payload.
	 */
	private static function method_expression( array $p ): string {
		if ( '' !== (string) $p['choice'] ) {
			return (string) $p['choice'];
		}
		if ( ! empty( $p['offered'] ) ) {
			return implode( '+', (array) $p['offered'] );
		}
		return 'ALL';
	}

	public function read( string $id ): array {
		$resp = $this->call( 'GET', '/payment/transId/' . rawurlencode( $id ) . '.json' );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		if ( ! self::answered_ok( $resp ) || ! isset( $data['status'] ) ) {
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
			'state'    => self::state( (string) $data['status'] ),
			'amount'   => isset( $data['price'] ) ? (int) $data['price'] : 0,
			'currency' => strtoupper( (string) ( $data['curr'] ?? '' ) ),
			'test'     => isset( $data['test'] ) ? filter_var( $data['test'], FILTER_VALIDATE_BOOLEAN ) : null,
			'method'   => isset( $data['method'] ) ? sanitize_text_field( (string) $data['method'] ) : '',
			'reason'   => isset( $data['paymentErrorReason'] ) ? sanitize_text_field( (string) $data['paymentErrorReason'] ) : '',
		);
	}

	/** Statuses of the "Payment statuses" page. */
	public static function state( string $status ): string {
		$map = array(
			'PENDING'    => 'pending',
			'AUTHORIZED' => 'authorized',
			'PAID'       => 'paid',
			'CANCELLED'  => 'cancelled',
		);
		return $map[ strtoupper( $status ) ] ?? 'pending';
	}

	public function close( string $id ): array {
		$resp = $this->call( 'DELETE', '/payment/transId/' . rawurlencode( $id ) . '.json' );
		$ok   = self::answered_ok( $resp );
		return array(
			'ok'    => $ok,
			'code'  => (int) $resp['code'],
			'error' => $ok ? '' : self::error_text( $resp ),
		);
	}


	public function methods( string $currency, string $country, string $lang, int $timeout = self::SHORT_TIMEOUT ): array {
		$query = array(
			'lang' => in_array( $lang, self::LANGS, true ) ? $lang : 'en',
			'curr' => $currency,
		);
		if ( in_array( $country, self::COUNTRIES, true ) ) {
			$query['country'] = $country;
		}
		$resp = $this->call( 'GET', '/method.json?' . http_build_query( $query ), null, $timeout );
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		$http = (int) $resp['code'] >= 200 && (int) $resp['code'] < 300;
		if ( ! $http || ! isset( $data['methods'] ) || ! is_array( $data['methods'] ) ) {
			return array(
				'ok'      => false,
				'methods' => array(),
				'code'    => (int) $resp['code'],
				'error'   => self::error_text( $resp ),
			);
		}

		$methods = array();
		foreach ( $data['methods'] as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			$methods[] = array(
				'id'    => (string) $row['id'],
				'label' => (string) ( $row['name'] ?? ( $row['name_short'] ?? $row['id'] ) ),
				'logo'  => (string) ( $row['logo'] ?? '' ),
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
	 * @param array<string,mixed>|null $body JSON body.
	 * @return array{code:int, data:mixed, error:string}
	 */
	private function call( string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT ): array {
		$headers = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
			'Authorization' => 'Basic ' . base64_encode( $this->merchant . ':' . $this->secret ),
			'Accept'        => 'application/json',
		);
		$payload = null;
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
			$payload                 = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		return $this->http( $method, self::BASE_URL . $path, $headers, $payload, $timeout );
	}

	/**
	 * The return code in the body decides: 0 is OK, anything else names the problem.
	 *
	 * @param array{code:int, data:mixed, error:string} $resp Result of a call.
	 */
	private static function answered_ok( array $resp ): bool {
		$data = is_array( $resp['data'] ) ? $resp['data'] : array();
		return (int) $resp['code'] >= 200 && (int) $resp['code'] < 300 && isset( $data['code'] ) && 0 === (int) $data['code'];
	}

	/** @param array{code:int, data:mixed, error:string} $resp Result of a call. */
	public static function error_text( array $resp ): string {
		if ( '' !== (string) $resp['error'] ) {
			return (string) $resp['error'];
		}
		$data = $resp['data'];
		if ( is_array( $data ) && isset( $data['message'] ) ) {
			return trim( (string) $data['message'] . ( isset( $data['code'] ) ? ' (' . (int) $data['code'] . ')' : '' ) );
		}
		return 'HTTP ' . (int) $resp['code'];
	}
}
