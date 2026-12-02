<?php
/**
 * Cross-request lock: one row in the options table, taken with INSERT IGNORE.
 *
 * add_option() cannot be used — WordPress runs it as INSERT … ON DUPLICATE KEY
 * UPDATE, so two requests would both "win". A lock older than TTL seconds is
 * treated as abandoned (a request that died while holding it).
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Support;

defined( 'ABSPATH' ) || exit;

class Lock {

	/** Seconds a held lock stays valid before the next caller takes it over. */
	const TTL = 30;

	/** Try every 0.1 s, $tries times. True only when this request holds the lock. */
	public static function wait( string $name, int $tries ): bool {
		for ( $i = 0; $i < $tries; $i++ ) {
			if ( self::acquire( $name ) ) {
				return true;
			}
			usleep( 100000 );
		}
		return false;
	}

	/**
	 * Under concurrent inserts of the same key MySQL 8 may pick one of them as a
	 * deadlock victim: that request simply does not get the lock this time and
	 * tries again, so the database error is expected and kept out of the log.
	 */
	public static function acquire( string $name ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $name, time() - self::TTL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return (int) $rows > 0;
	}

	public static function release( string $name ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		for ( $i = 0; $i < 5; $i++ ) {
			if ( false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				break;
			}
			usleep( 50000 );
		}
		$wpdb->suppress_errors( $suppress );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
