<?php
/**
 * Core plugin class: loads every file and constructs the components.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads components and wires cross-cutting hooks.
 *
 * Every class file is required in every context (admin-ajax, REST, cron and
 * WP-CLI included). Components only add hooks in their constructors. The
 * admin components are constructed on admin requests only, through
 * boot_admin_components().
 */
final class WPDEVART_CEO {

	/**
	 * Singleton instance.
	 *
	 * @var WPDEVART_CEO|null
	 */
	private static $instance = null;

	/**
	 * Order statuses and the email bridges.
	 *
	 * @var WPDEVART_CEO_Statuses|null
	 */
	public $statuses = null;

	/**
	 * The "Open for changes" hold and its release.
	 *
	 * @var WPDEVART_CEO_Hold|null
	 */
	public $hold = null;

	/**
	 * Refunds and difference orders.
	 *
	 * @var WPDEVART_CEO_Money|null
	 */
	public $money = null;

	/**
	 * Buttons, the change page and its forms.
	 *
	 * @var WPDEVART_CEO_Frontend|null
	 */
	public $frontend = null;

	/**
	 * The plugin's emails.
	 *
	 * @var WPDEVART_CEO_Emails|null
	 */
	public $emails = null;

	/**
	 * The "Change or cancel order" block.
	 *
	 * @var WPDEVART_CEO_Blocks|null
	 */
	public $blocks = null;

	/**
	 * Elementor widget loader.
	 *
	 * @var WPDEVART_CEO_Elementor|null
	 */
	public $elementor = null;

	/**
	 * Personal data export, erasure and policy text.
	 *
	 * @var WPDEVART_CEO_Privacy|null
	 */
	public $privacy = null;

	/**
	 * Links to the other WpDevArt plugins.
	 *
	 * @var WPDEVART_CEO_Own_Plugins|null
	 */
	public $own_plugins = null;

	/**
	 * Settings screen and admin shell (admin requests only).
	 *
	 * @var WPDEVART_CEO_Settings|null
	 */
	public $settings = null;

	/**
	 * Product switches (admin requests only).
	 *
	 * @var WPDEVART_CEO_Product_Fields|null
	 */
	public $product_fields = null;

	/**
	 * Orders list column and filter, order box (admin requests only).
	 *
	 * @var WPDEVART_CEO_Admin_Orders|null
	 */
	public $admin_orders = null;

	/**
	 * Requests screen (admin requests only).
	 *
	 * @var WPDEVART_CEO_Requests_Screen|null
	 */
	public $requests_screen = null;

	/**
	 * Custom setting controls (admin requests only).
	 *
	 * @var WPDEVART_CEO_Settings_Fields|null
	 */
	public $settings_fields = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return WPDEVART_CEO
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();

			/**
			 * Fires once every component of the plugin is loaded (plugins_loaded,
			 * priority 20). Add-ons boot after this.
			 *
			 * @param WPDEVART_CEO $plugin The plugin instance.
			 */
			do_action( 'wpdevart_ceo_loaded', self::$instance );
		}

		return self::$instance;
	}

	/**
	 * Load files and register components.
	 */
	private function __construct() {
		$this->includes();

		$this->statuses    = new WPDEVART_CEO_Statuses();
		$this->hold        = new WPDEVART_CEO_Hold();
		$this->money       = new WPDEVART_CEO_Money();
		$this->frontend    = new WPDEVART_CEO_Frontend();
		$this->emails      = new WPDEVART_CEO_Emails();
		$this->blocks      = new WPDEVART_CEO_Blocks();
		$this->elementor   = new WPDEVART_CEO_Elementor();
		$this->privacy     = new WPDEVART_CEO_Privacy();
		$this->own_plugins = new WPDEVART_CEO_Own_Plugins();

		// The custom setting types are sanitized wherever settings are stored.
		WPDEVART_CEO_Settings_Fields::register_sanitizers();

		if ( is_admin() ) {
			$this->boot_admin_components();
		}

		add_action( 'init', array( 'WPDEVART_CEO_Install', 'maybe_update' ), 5 );
	}

	/**
	 * Require every file of the plugin.
	 */
	private function includes() {
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/wpdevart-ceo-functions.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-install.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-stats.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-order.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-statuses.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-window.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-hold.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-lock.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-money.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-changes.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-links.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-frontend.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-emails.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-blocks.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/class-wpdevart-ceo-privacy.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/integrations/elementor/class-wpdevart-ceo-elementor.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/integrations/class-wpdevart-ceo-own-plugins.php';

		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-settings-schema.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-settings.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-settings-fields.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-product-fields.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-admin-orders.php';
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/admin/class-wpdevart-ceo-requests-screen.php';
	}

	/**
	 * Construct the admin components that do not exist yet (idempotent).
	 */
	public function boot_admin_components() {
		if ( ! $this->settings instanceof WPDEVART_CEO_Settings ) {
			$this->settings = new WPDEVART_CEO_Settings();
		}

		if ( ! $this->settings_fields instanceof WPDEVART_CEO_Settings_Fields ) {
			$this->settings_fields = new WPDEVART_CEO_Settings_Fields();
		}

		if ( ! $this->product_fields instanceof WPDEVART_CEO_Product_Fields ) {
			$this->product_fields = new WPDEVART_CEO_Product_Fields();
		}

		if ( ! $this->admin_orders instanceof WPDEVART_CEO_Admin_Orders ) {
			$this->admin_orders = new WPDEVART_CEO_Admin_Orders();
		}

		if ( ! $this->requests_screen instanceof WPDEVART_CEO_Requests_Screen ) {
			$this->requests_screen = new WPDEVART_CEO_Requests_Screen();
		}
	}
}
