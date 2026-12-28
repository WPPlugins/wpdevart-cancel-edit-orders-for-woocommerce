<?php
/**
 * A short per-order lock around every change, so a double click, two
 * browser tabs or a customer and a shop manager acting at the same moment
 * never apply the same change twice.
 *
 * The lock is a row in the options table, written straight to the
 * database: an INSERT IGNORE on the unique option name succeeds for one
 * request only, whatever the object cache holds (add_option() is not atomic:
 * it checks first, then inserts or updates). A lock older than a minute is
 * stale; taking it over is a conditional update that only one request wins.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-order lock (static, no hooks).
 */
class WPDEVART_CEO_Lock {

	/**
	 * Seconds after which a lock is stale.
	 */
	const TTL = 60;

	/**
	 * Option name of an order's lock.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private static function key( $order_id ) {
		return 'wpdevart_ceo_lock_' . absint( $order_id );
	}

	/**
	 * Take the lock of an order.
	 *
	 * @param int $order_id Order id.
	 * @return bool Whether this request holds the lock now.
	 */
	public static function acquire( $order_id ) {
		global $wpdb;

		$key = self::key( $order_id );
		$now = (string) time();

		// Twice: the holder may release the lock between the insert and the read.
		for ( $try = 0; $try < 2; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock needs the database itself.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $now ) );

			if ( 1 === (int) $inserted ) {
				wp_cache_delete( $key, 'options' );

				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the current lock, never a cached copy.
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );

			if ( null === $since ) {
				continue;
			}

			if ( time() - (int) $since <= self::TTL ) {
				return false;
			}

			// Stale: only the request that still sees the old time takes it over.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock needs the database itself.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $key, $since ) );

			wp_cache_delete( $key, 'options' );

			return 1 === (int) $updated;
		}

		return false;
	}

	/**
	 * Release the lock of an order.
	 *
	 * @param int $order_id Order id.
	 */
	public static function release( $order_id ) {
		global $wpdb;

		$key = self::key( $order_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row is written straight to the database too.
		$wpdb->delete( $wpdb->options, array( 'option_name' => $key ), array( '%s' ) );
		wp_cache_delete( $key, 'options' );
	}
}
