<?php
/**
 * What the gateways need from a payment provider, in one shape for GoPay and Comgate.
 *
 * Every call returns an array with `ok`, `code` and `error`. `code` is the HTTP status,
 * 0 means the request never got an answer (network, DNS, timeout), so callers can tell
 * "no answer" from "the provider said no". Credentials go out only in the Authorization
 * header and are never logged.
 *
 * read() gives the payment as:
 *   state    created    | nobody has tried to pay yet
 *            pending    | open, the result is not known
 *            waiting    | the buyer has paid or is paying, the money is on its way
 *            authorized | an amount is reserved on the card
 *            paid | partially_refunded | refunded | cancelled
 *   amount   in minor units (int), currency, test (bool|null: null when the provider
 *            does not say), method, reason (why it was declined).
 *
 * An unknown state from the provider reads as "pending": never as paid, never as failed.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Api;

defined( 'ABSPATH' ) || exit;

abstract class Provider {

	const TIMEOUT = 25;

	/** The list of methods may be asked for during a page view. */
	const SHORT_TIMEOUT = 6;

	/** @var bool */
	protected $test;

	/** @return string Name for notes and messages. */
	abstract public function brand(): string;

	/**
	 * Open a payment.
	 *
	 * @param array<string,mixed> $p See Gateway\Payload::build().
	 * @return array{ok:bool, id:string, url:string, code:int, error:string}
	 */
	abstract public function create( array $p ): array;

	/** @return array<string,mixed> See the class comment. */
	abstract public function read( string $id ): array;

	/**
	 * Close an open payment so an old tab cannot pay it.
	 *
	 * @return array{ok:bool, code:int, error:string}
	 */
	abstract public function close( string $id ): array;

	/** Whether close() exists at this provider. Without it an open payment is reused. */
	abstract public function can_close(): bool;


	/**
	 * The payment methods the merchant has enabled.
	 *
	 * @return array{ok:bool, methods:array<int,array{id:string,label:string,logo:string}>, code:int, error:string}
	 */
	abstract public function methods( string $currency, string $country, string $lang, int $timeout = self::SHORT_TIMEOUT ): array;

	/** @return array<int,string> ISO 4217 currencies the provider accepts. */
	abstract public function currencies(): array;

	/**
	 * Lowest and highest amount of a payment, in minor units, when documented.
	 *
	 * @return array{min:int,max:int}|array{}
	 */
	public function limits( string $currency ): array {
		unset( $currency );
		return array();
	}


	/** An order total in the minor units of the provider. */
	public function minor( float $total, string $currency ): int {
		unset( $currency );
		return (int) round( $total * 100 );
	}

	public function is_test(): bool {
		return $this->test;
	}

	/**
	 * @param array<string,string> $headers Request headers.
	 * @param string|array<string,mixed>|null $body Request body.
	 * @return array{code:int, data:mixed, error:string}
	 */
	protected function http( string $method, string $url, array $headers, $body = null, int $timeout = self::TIMEOUT ): array {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'code'  => 0,
				'data'  => null,
				'error' => $response->get_error_message(),
			);
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'data'  => null === $data ? $raw : $data,
			'error' => '',
		);
	}

	/**
	 * Name in the language of the buyer, from a provider's {cs: …, en: …} object.
	 *
	 * @param mixed $labels Label object.
	 */
	protected static function pick_label( $labels, string $lang ): string {
		if ( is_string( $labels ) ) {
			return $labels;
		}
		if ( ! is_array( $labels ) ) {
			return '';
		}
		foreach ( array( strtolower( $lang ), 'en', 'cs' ) as $key ) {
			if ( isset( $labels[ $key ] ) && is_string( $labels[ $key ] ) && '' !== $labels[ $key ] ) {
				return $labels[ $key ];
			}
		}
		foreach ( $labels as $label ) {
			if ( is_string( $label ) && '' !== $label ) {
				return $label;
			}
		}
		return '';
	}
}
