<?php
/**
 * Uninstall: removes the plugin's data when the merchant chose so (Tools tab
 * › "Delete data on uninstall"), on every site of a network.
 *
 * Notes, refunds and linked orders on the store's orders are never removed.
 * Scheduled jobs, transients and order locks are always cleared. With the
 * cleanup on, the settings of the plugin's emails go too. Orders in the plugin's
 * own statuses were already moved to WooCommerce statuses on deactivation.
 *
 * @package WPDEVART_CEO
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean up one site.
 */
function wpdevart_ceo_uninstall_site() {
	global $wpdb;

	wp_clear_scheduled_hook( 'wpdevart_ceo_sweep' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'wpdevart-ceo' );
	}

	// Catch-up marker for a reactivation that will not come, and the request
	// to flush the rewrite rules.
	delete_option( 'wpdevart_ceo_deactivated' );
	delete_option( 'wpdevart_ceo_flush_rewrite' );

	// Per-user notice queues and other transients, and order locks left by a
	// request that ended while it held one.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wpdevart\_ceo\_%' OR option_name LIKE '\_transient\_timeout\_wpdevart\_ceo\_%' OR option_name LIKE 'wpdevart\_ceo\_lock\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall.

	$settings = get_option( 'wpdevart_ceo_settings', array() );

	if ( ! is_array( $settings ) || ! isset( $settings['uninstall_cleanup'] ) || 'yes' !== $settings['uninstall_cleanup'] ) {
		return;
	}

	foreach ( array( 'wpdevart_ceo_settings', 'wpdevart_ceo_version', 'wpdevart_ceo_db_version', 'wpdevart_ceo_installed', 'wpdevart_ceo_milestones', 'wpdevart_ceo_stats', 'wpdevart_ceo_link_secret' ) as $option ) {
		delete_option( $option );
	}

	// The settings WooCommerce keeps for the plugin's emails (on/off,
	// subject, heading, recipients), and their copies made in the block
	// email editor. The ids are WPDEVART_CEO_Emails::classes().
	foreach ( array( 'wpdevart_ceo_order_changed', 'wpdevart_ceo_order_cancelled', 'wpdevart_ceo_request_received', 'wpdevart_ceo_request_declined', 'wpdevart_ceo_admin_order_changed', 'wpdevart_ceo_admin_new_request', 'wpdevart_ceo_admin_manual_refund' ) as $email_id ) {
		delete_option( 'woocommerce_' . $email_id . '_settings' );

		$template = 'woocommerce_email_templates_' . $email_id . '_post_id';
		$post_id  = (int) get_option( $template );

		if ( $post_id > 0 && 'woo_email' === get_post_type( $post_id ) ) {
			wp_delete_post( $post_id, true );
		}

		delete_option( $template );
	}

	// The "no changes" and "no cancellation" switches on products.
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_wpdevart_ceo_no_change', '_wpdevart_ceo_no_cancel' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time cleanup on uninstall.

	delete_metadata( 'user', 0, '_wpdevart_ceo_review_dismissed', '', true );
}

if ( is_multisite() ) {
	$wpdevart_ceo_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $wpdevart_ceo_sites as $wpdevart_ceo_site ) {
		switch_to_blog( $wpdevart_ceo_site );
		wpdevart_ceo_uninstall_site();
		restore_current_blog();
	}
} else {
	wpdevart_ceo_uninstall_site();
}
