<?php
/**
 * Plugin Name:          WpDevArt: Cancel & Edit Orders for WooCommerce
 * Description:          Let customers cancel or change their own orders for a set time after checkout: whole orders or single items, addresses, sizes and quantities, with refunds and pay-the-difference links handled for you.
 * Version:              1.0.0
 * Author:               wpdevart
 * Author URI:           https://wpdevart.com/
 * Plugin URI:           https://wpdevart.com/woocommerce-order-cancel-edit-plugin
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wpdevart-cancel-edit-orders-for-woocommerce
 * Domain Path:          /languages
 * Requires at least:    6.1
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * WC tested up to:      11.2
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

define( 'WPDEVART_CEO_VERSION', '1.0.0' );
// Extension API level: raised whenever add-on hooks or public signatures are
// added, so the premium add-on can check for the hooks it needs
// (independent of the version number).
define( 'WPDEVART_CEO_API', 2 );
define( 'WPDEVART_CEO_PLUGIN_FILE', __FILE__ );
define( 'WPDEVART_CEO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPDEVART_CEO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPDEVART_CEO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Install on activation (every site of the network when network-activated).
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 */
function wpdevart_ceo_activate( $network_wide = false ) {
	require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-install.php';

	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			WPDEVART_CEO_Install::install();
			restore_current_blog();
		}
	} else {
		WPDEVART_CEO_Install::install();
	}
}
register_activation_hook( __FILE__, 'wpdevart_ceo_activate' );

/**
 * Clean up per-site state on deactivation.
 *
 * @param bool $network_wide Whether the plugin is being network-deactivated.
 */
function wpdevart_ceo_deactivate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			wpdevart_ceo_clear_site_state( true );
			restore_current_blog();
		}
	} else {
		wpdevart_ceo_clear_site_state();
	}
}
register_deactivation_hook( __FILE__, 'wpdevart_ceo_deactivate' );

/**
 * Remove every scheduled job the plugin owns.
 *
 * Orders in the plugin's statuses move to WooCommerce statuses first: held
 * orders go on to Processing, open requests back to their earlier status.
 *
 * @param bool $switched Whether this runs inside switch_to_blog() for another site of the network.
 */
function wpdevart_ceo_clear_site_state( $switched = false ) {
	// Orders must never stay in a status WooCommerce no longer knows.
	if ( class_exists( 'WPDEVART_CEO_Statuses' ) ) {
		WPDEVART_CEO_Statuses::resolve_all();
	}

	wp_clear_scheduled_hook( 'wpdevart_ceo_sweep' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'wpdevart-ceo' );
	}

	// The expiry of unpaid difference orders and the change of those paid
	// while the plugin is off catch up after a reactivation (hourly sweep).
	if ( ! get_option( 'wpdevart_ceo_deactivated' ) ) {
		update_option( 'wpdevart_ceo_deactivated', time(), false );
	}

	/**
	 * Fires when the plugin is deactivated on a site.
	 *
	 * @param bool $switched Whether this runs inside switch_to_blog().
	 */
	do_action( 'wpdevart_ceo_deactivate', $switched );
}

/**
 * Install on newly created network sites when the plugin is network-active.
 *
 * @param WP_Site $new_site The new site.
 */
function wpdevart_ceo_initialize_new_site( $new_site ) {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( ! is_plugin_active_for_network( WPDEVART_CEO_PLUGIN_BASENAME ) ) {
		return;
	}

	require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-install.php';

	switch_to_blog( $new_site->blog_id );
	WPDEVART_CEO_Install::install();
	restore_current_blog();
}
add_action( 'wp_initialize_site', 'wpdevart_ceo_initialize_new_site', 900 );

/**
 * Declare compatibility with WooCommerce HPOS and the Cart/Checkout Blocks.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Bootstrap the plugin once all plugins are loaded.
 */
function wpdevart_ceo_init_plugin() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wpdevart_ceo_woocommerce_missing_notice' );
		return;
	}

	require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo.php';
	WPDEVART_CEO::instance();
}
add_action( 'plugins_loaded', 'wpdevart_ceo_init_plugin', 20 );

/**
 * Admin notice on the Plugins screen when WooCommerce is not active.
 */
function wpdevart_ceo_woocommerce_missing_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'WpDevArt: Cancel & Edit Orders for WooCommerce requires WooCommerce to be installed and active.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	echo '</p></div>';
}
