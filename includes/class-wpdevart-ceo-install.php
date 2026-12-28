<?php
/**
 * Installer: version bookkeeping and the first-run state.
 *
 * The plugin needs no tables and no pages: settings live in one option
 * that holds only the merchant's changes.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation and upgrades.
 */
class WPDEVART_CEO_Install {

	/**
	 * Data version: bump when stored data needs an upgrade step.
	 */
	const DB_VERSION = '1';

	/**
	 * Run on activation.
	 */
	public static function install() {
		$fresh = false === get_option( 'wpdevart_ceo_version', false );

		if ( $fresh ) {
			// A one-time pointer to the settings screen.
			set_transient( 'wpdevart_ceo_activation_notice', 1, DAY_IN_SECONDS );
			update_option( 'wpdevart_ceo_installed', time(), false );
		}

		// The rewrite rules may have been rebuilt while the plugin was off
		// (a permalinks save, another plugin): add the change page again.
		update_option( 'wpdevart_ceo_flush_rewrite', 1, false );

		self::maybe_update();
	}

	/**
	 * Upgrade stored data when the plugin version changed (runs on init 5).
	 */
	public static function maybe_update() {
		if ( WPDEVART_CEO_VERSION === get_option( 'wpdevart_ceo_version' ) && self::DB_VERSION === get_option( 'wpdevart_ceo_db_version' ) ) {
			return;
		}

		update_option( 'wpdevart_ceo_version', WPDEVART_CEO_VERSION, true );
		update_option( 'wpdevart_ceo_db_version', self::DB_VERSION, false );

		// The My Account endpoint of the change page needs fresh rewrite rules.
		update_option( 'wpdevart_ceo_flush_rewrite', 1, false );

		/**
		 * Fires after the plugin's stored version changed.
		 */
		do_action( 'wpdevart_ceo_updated' );
	}
}
