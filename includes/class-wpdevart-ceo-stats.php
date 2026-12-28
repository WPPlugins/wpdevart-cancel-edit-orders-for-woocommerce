<?php
/**
 * Daily counters behind the 30-day summary: what customers changed,
 * cancelled and paid. Kept in one small option, pruned to 60 days.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Summary counters (static, no hooks).
 */
class WPDEVART_CEO_Stats {

	/**
	 * Option that holds the counters: Y-m-d => counter => number.
	 */
	const OPTION = 'wpdevart_ceo_stats';

	/**
	 * Days of history kept.
	 */
	const KEEP_DAYS = 60;

	/**
	 * Counters a day can hold.
	 *
	 * changed / cancelled / items_cancelled / requests / self_service:
	 * counts. refunded / collected: amounts in the store currency.
	 * other_currencies: events in another currency (counted, not summed).
	 *
	 * @return string[]
	 */
	public static function counters() {
		return array( 'changed', 'cancelled', 'items_cancelled', 'requests', 'self_service', 'refunded', 'collected', 'other_currencies' );
	}

	/**
	 * Add to today's counters.
	 *
	 * @param array  $add      Counter => amount to add (unknown counters are ignored).
	 * @param string $currency Currency of the money counters ('' = store currency).
	 */
	public static function add( array $add, $currency = '' ) {
		$data  = self::load();
		$today = wp_date( 'Y-m-d' );
		$day   = isset( $data[ $today ] ) && is_array( $data[ $today ] ) ? $data[ $today ] : array();
		// The store's own currency (currency switchers change
		// get_woocommerce_currency() per visitor).
		$other = '' !== $currency && $currency !== get_option( 'woocommerce_currency' );

		foreach ( $add as $counter => $amount ) {
			if ( ! in_array( $counter, self::counters(), true ) || ! is_numeric( $amount ) ) {
				continue;
			}

			if ( $other && in_array( $counter, array( 'refunded', 'collected' ), true ) ) {
				$counter = 'other_currencies';
				$amount  = 1;
			}

			$day[ $counter ] = ( isset( $day[ $counter ] ) ? (float) $day[ $counter ] : 0 ) + (float) $amount;
		}

		$data[ $today ] = $day;

		// Prune old days.
		$cutoff = wp_date( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );

		foreach ( array_keys( $data ) as $date ) {
			if ( ! is_string( $date ) || $date < $cutoff ) {
				unset( $data[ $date ] );
			}
		}

		update_option( self::OPTION, $data, false );
	}

	/**
	 * Totals of the last $days days (today included).
	 *
	 * @param int $days Number of days.
	 * @return array Counter => total.
	 */
	public static function summary( $days = 30 ) {
		$data   = self::load();
		$cutoff = wp_date( 'Y-m-d', time() - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS );
		$totals = array_fill_keys( self::counters(), 0 );

		foreach ( $data as $date => $day ) {
			if ( ! is_string( $date ) || $date < $cutoff || ! is_array( $day ) ) {
				continue;
			}

			foreach ( self::counters() as $counter ) {
				$totals[ $counter ] += isset( $day[ $counter ] ) ? (float) $day[ $counter ] : 0;
			}
		}

		foreach ( array( 'changed', 'cancelled', 'items_cancelled', 'requests', 'self_service', 'other_currencies' ) as $count ) {
			$totals[ $count ] = (int) round( $totals[ $count ] );
		}

		return $totals;
	}

	/**
	 * The stored counters.
	 *
	 * @return array
	 */
	private static function load() {
		$data = get_option( self::OPTION, array() );

		return is_array( $data ) ? $data : array();
	}
}
