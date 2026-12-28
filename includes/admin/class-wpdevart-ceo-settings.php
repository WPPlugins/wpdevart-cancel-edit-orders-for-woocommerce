<?php
/**
 * Admin menu, settings page and shared admin chrome.
 *
 * Same admin shell as the other WpDevArt plugins: a top-level menu with
 * Settings / Featured Themes / Featured Plugins / Support entries, a tabbed
 * card with sectioned rows, toggles, a sticky AJAX save bar and a plain
 * POST fallback, the Premium tab, the getting-started checklist, the live
 * preview, the review request, the activation notice and the flash-notice
 * printer.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, settings screen, header band and admin notices.
 */
class WPDEVART_CEO_Settings {

	/**
	 * Menu / page slug.
	 */
	const PAGE = 'wpdevart-ceo-settings';

	/**
	 * Hook suffix of the settings screen.
	 */
	const SCREEN = 'toplevel_page_wpdevart-ceo-settings';

	/**
	 * wordpress.org support forum (the "Support or Any Ideas?" submenu and the
	 * header "Get Support" button).
	 */
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/wpdevart-cancel-edit-orders-for-woocommerce/';

	/**
	 * Product page on wpdevart.com ("Get Premium", Premium tab).
	 */
	const PREMIUM_URL = 'https://wpdevart.com/woocommerce-order-cancel-edit-plugin';

	/**
	 * Review form on wordpress.org (review request).
	 */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/wpdevart-cancel-edit-orders-for-woocommerce/reviews/#new-post';

	/**
	 * User meta that records a dismissed review request.
	 */
	const REVIEW_META = '_wpdevart_ceo_review_dismissed';

	/**
	 * Hook suffixes of the Featured Themes / Featured Plugins pages, used
	 * to scope their stylesheet.
	 *
	 * @var string[]
	 */
	private $featured_hooks = array();

	/**
	 * Product category options (id => name with parent path), per request.
	 *
	 * @var array|null
	 */
	private $category_options = null;

	/**
	 * Constructor: hooks only (constructed on admin requests).
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 60 );
		add_action( 'admin_notices', array( $this, 'activation_notice' ) );
		add_action( 'admin_notices', array( $this, 'queued_notices' ) );
		add_action( 'admin_notices', array( $this, 'review_notice' ) );
		add_action( 'admin_print_footer_scripts', array( $this, 'support_link_new_tab' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
		add_action( 'wp_ajax_wpdevart_ceo_save_settings', array( $this, 'ajax_save' ) );
		add_action( 'wp_ajax_wpdevart_ceo_reset_settings', array( $this, 'ajax_reset' ) );
		add_action( 'wp_ajax_wpdevart_ceo_dismiss_review', array( $this, 'ajax_dismiss_review' ) );
		add_action( 'admin_post_wpdevart_ceo_go_live', array( $this, 'handle_go_live' ) );
		add_action( 'admin_notices', array( $this, 'preview_notice' ) );
		add_action( 'wpdevart_ceo_settings_saved', array( $this, 'after_save' ), 10, 2 );
		add_filter( 'plugin_action_links_' . WPDEVART_CEO_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a>' );

		return $links;
	}

	/**
	 * URL of the settings screen.
	 *
	 * @param string $tab Optional tab id.
	 * @return string
	 */
	public static function page_url( $tab = '' ) {
		$args = array( 'page' => self::PAGE );

		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Enqueue the admin design system on the plugin screens only: the
	 * settings screen and the add-on screens of wpdevart_ceo_shell_hooks
	 * (API level 2) get the settings styles and script, the Featured pages
	 * their own stylesheet.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin( $hook ) {
		if ( in_array( $hook, $this->featured_hooks, true ) ) {
			wp_enqueue_style( 'wpdevart-ceo-admin-featured', WPDEVART_CEO_PLUGIN_URL . 'assets/css/wpdevart-ceo-admin-featured.css', array(), wpdevart_ceo_asset_version( 'assets/css/wpdevart-ceo-admin-featured.css' ) );
			return;
		}

		if ( ! is_scalar( $hook ) || ! in_array( (string) $hook, $this->shell_hooks(), true ) ) {
			return;
		}

		// WooCommerce registers woocommerce_admin_styles and wc-enhanced-select
		// on every admin screen; dependencies resolve when they are printed.
		wp_enqueue_style( 'wpdevart-ceo-admin-settings', WPDEVART_CEO_PLUGIN_URL . 'assets/css/wpdevart-ceo-admin-settings.css', array( 'wp-color-picker', 'woocommerce_admin_styles' ), wpdevart_ceo_asset_version( 'assets/css/wpdevart-ceo-admin-settings.css' ) );
		wp_enqueue_script( 'wpdevart-ceo-admin-settings', WPDEVART_CEO_PLUGIN_URL . 'assets/js/wpdevart-ceo-admin-settings.js', array( 'jquery', 'wp-color-picker', 'wc-enhanced-select' ), wpdevart_ceo_asset_version( 'assets/js/wpdevart-ceo-admin-settings.js' ), true );

		wp_localize_script(
			'wpdevart-ceo-admin-settings',
			'wpdevartCeoAdmin',
			array(
				'i18n' => array(
					'save'         => __( 'Save Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'saving'       => __( 'Saving…', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'saved'        => __( 'Saved ✓', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'error'        => __( 'The settings could not be saved. Please try again.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'unsaved'      => __( 'You have unsaved changes. Leave this tab and lose them?', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'copied'       => __( 'Copied', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'resetConfirm' => __( 'Reset all settings on this tab to their defaults? This cannot be undone.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'resetting'    => __( 'Restoring defaults…', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'running'      => __( 'Working…', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'runError'     => __( 'That did not work. Please try again.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					/* translators: %s: title of the setting this one depends on, such as "Show in product lists". */
					'requires'     => __( 'Unavailable: turn on “%s” to use this setting.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Open the "Support or Any Ideas?" menu link in a new tab (the menu API
	 * cannot set a target attribute).
	 */
	public function support_link_new_tab() {
		wp_print_inline_script_tag( 'document.querySelectorAll(\'#adminmenu a[href*="wordpress.org/support/plugin/wpdevart-cancel-edit-orders-for-woocommerce"]\').forEach(function(a){a.target="_blank";a.rel="noopener";});' );
	}

	/**
	 * Scope the admin design system with a body class on our screens (the
	 * settings screen and the add-on screens of wpdevart_ceo_shell_hooks).
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public function admin_body_class( $classes ) {
		if ( $this->is_shell_screen() ) {
			$classes .= ' wpdevart-ceo-admin';
		}

		return $classes;
	}

	/**
	 * Whether the current admin screen is the settings screen (notices that
	 * belong to it alone; add-on screens are shell screens, not this).
	 *
	 * @return bool
	 */
	private static function is_settings_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && self::SCREEN === $screen->id;
	}

	/**
	 * Admin screens that use the plugin's admin look (API level 2): the
	 * settings screen plus the add-on screens added through
	 * wpdevart_ceo_shell_hooks, de-duplicated and cast to strings.
	 *
	 * @return string[] Admin page hook suffixes.
	 */
	private function shell_hooks() {
		/**
		 * Filter the admin screens that use the plugin's admin look (the
		 * settings styles and script and the body class wpdevart-ceo-admin),
		 * so add-on screens under the plugin's menu share it. Add the hook
		 * suffix of the screen (what add_submenu_page() returns; it is also
		 * the screen id). API level 2.
		 *
		 * @param string[] $hook_suffixes Admin page hook suffixes; default the settings screen.
		 */
		$hooks = apply_filters( 'wpdevart_ceo_shell_hooks', array( self::SCREEN ) );
		$clean = array();

		foreach ( is_array( $hooks ) ? $hooks : array( self::SCREEN ) as $hook ) {
			if ( is_scalar( $hook ) && '' !== (string) $hook ) {
				$clean[] = (string) $hook;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Whether the current admin screen is one of the shell screens.
	 *
	 * @return bool
	 */
	private function is_shell_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && in_array( (string) $screen->id, $this->shell_hooks(), true );
	}

	/**
	 * AJAX save endpoint (the form still works as a plain POST without JS).
	 *
	 * The success payload is `message` plus `notices`: the notices queued with
	 * wpdevart_ceo_add_notice() during this save (by wpdevart_ceo_settings_saved
	 * listeners, field sanitizers), so the settings script shows them at once,
	 * where admin notices appear; with notices, `message` says to read them
	 * there. Notices queued before the save stay queued
	 * for the next admin page. Each notice is `type` (success|warning|error|
	 * info), `message` (plain text), `link_url` (http or https, or '') and
	 * `link_text`. Added in 1.0.0, API level 2 (additive).
	 */
	public function ajax_save() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to change these settings.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ), 403 );
		}

		check_ajax_referer( 'wpdevart_ceo_save_settings', 'wpdevart_ceo_nonce' );

		$earlier = wpdevart_ceo_take_notices();
		$saved   = $this->process_save();
		$queued  = wpdevart_ceo_take_notices();

		// Earlier notices go back to the queue, in their order.
		self::requeue_notices( $earlier );

		if ( $saved ) {
			$notices = self::notices_payload( $queued );

			// The save bar (a live region, where the user pressed Save) points
			// to the notices, which appear at the top of the page.
			$message = $notices
				? _n( 'Settings saved. Please read the notice at the top of the page.', 'Settings saved. Please read the notices at the top of the page.', count( $notices ), 'wpdevart-cancel-edit-orders-for-woocommerce' )
				: __( 'Settings saved.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			wp_send_json_success(
				array(
					'message' => $message,
					'notices' => $notices,
				)
			);
		}

		// The error branch of the script shows no notices: keep them queued.
		self::requeue_notices( $queued );

		wp_send_json_error( array( 'message' => __( 'The settings could not be saved.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) );
	}

	/**
	 * Queue notices taken with wpdevart_ceo_take_notices() again.
	 *
	 * @param array $notices Notices.
	 */
	private static function requeue_notices( $notices ) {
		foreach ( (array) $notices as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice['message'] ) || ! is_scalar( $notice['message'] ) ) {
				continue;
			}

			wpdevart_ceo_add_notice(
				(string) $notice['message'],
				isset( $notice['type'] ) && is_string( $notice['type'] ) ? $notice['type'] : 'info',
				isset( $notice['link_url'] ) && is_scalar( $notice['link_url'] ) ? (string) $notice['link_url'] : '',
				isset( $notice['link_text'] ) && is_scalar( $notice['link_text'] ) ? (string) $notice['link_text'] : ''
			);
		}
	}

	/**
	 * Queued notices as the AJAX save returns them: plain values the
	 * settings script inserts as text (never as HTML).
	 *
	 * @param array $notices Notices from wpdevart_ceo_take_notices().
	 * @return array[] Each: type, message, link_url, link_text.
	 */
	private static function notices_payload( $notices ) {
		$payload = array();

		foreach ( (array) $notices as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice['message'] ) || ! is_scalar( $notice['message'] ) || '' === trim( (string) $notice['message'] ) ) {
				continue;
			}

			$type = isset( $notice['type'] ) && in_array( $notice['type'], array( 'success', 'warning', 'error', 'info' ), true ) ? $notice['type'] : 'info';
			$url  = isset( $notice['link_url'] ) && is_scalar( $notice['link_url'] ) ? esc_url_raw( (string) $notice['link_url'], array( 'http', 'https' ) ) : '';
			$text = isset( $notice['link_text'] ) && is_scalar( $notice['link_text'] ) ? (string) $notice['link_text'] : '';

			$payload[] = array(
				'type'      => $type,
				'message'   => (string) $notice['message'],
				'link_url'  => '' !== $url && '' !== $text ? $url : '',
				'link_text' => '' !== $url && '' !== $text ? $text : '',
			);
		}

		return $payload;
	}

	/**
	 * AJAX reset endpoint.
	 */
	public function ajax_reset() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to change these settings.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ), 403 );
		}

		check_ajax_referer( 'wpdevart_ceo_save_settings', 'wpdevart_ceo_nonce' );

		if ( $this->process_reset() ) {
			wp_send_json_success( array( 'message' => __( 'Default settings restored.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'The settings could not be reset.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) );
	}

	/**
	 * AJAX: the current user dismissed the review request (for good).
	 */
	public function ajax_dismiss_review() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ), 403 );
		}

		check_ajax_referer( 'wpdevart_ceo_dismiss_review', 'nonce' );

		update_user_meta( get_current_user_id(), self::REVIEW_META, time() );

		wp_send_json_success();
	}

	/**
	 * admin-post: show the Change and Cancel buttons to every customer
	 * (checklist and the test-mode notice).
	 */
	public function handle_go_live() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'wpdevart_ceo_go_live' );

		wpdevart_ceo_update_settings( array( 'store_mode' => 'live' ), 'go_live' );

		wpdevart_ceo_add_notice( __( 'Customers can now change and cancel their orders.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'success' );

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * After any save: going live and reviewing the cancellation settings are
	 * milestones of the checklist.
	 *
	 * @param string $tab      Tab id or context.
	 * @param array  $settings Stored overrides.
	 */
	public function after_save( $tab, $settings ) {
		// Go live adds its own notice.
		if ( isset( $settings['store_mode'] ) && 'live' === $settings['store_mode'] && wpdevart_ceo_mark_milestone( 'went_live' ) && 'go_live' !== $tab ) {
			wpdevart_ceo_add_notice( __( 'Customers can now change and cancel their orders.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'success' );
		}

		if ( 'cancel' === $tab ) {
			wpdevart_ceo_mark_milestone( 'cancel_reviewed' );
		}
	}

	/**
	 * A notice on the settings screen while the plugin is in test mode.
	 */
	public function preview_notice() {
		if ( ! self::is_settings_screen() || ! wpdevart_ceo_is_preview() || ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			return;
		}

		echo '<div class="notice notice-info wpdevart-ceo-preview-notice"><p>';
		esc_html_e( 'Test mode: only shop managers see the Change and Cancel buttons. Place a test order, try a change and a cancellation, then go live.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		echo ' <a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpdevart_ceo_go_live' ), 'wpdevart_ceo_go_live' ) ) . '">' . esc_html__( 'Go live', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Restore the current tab's fields to their defaults.
	 *
	 * @return bool Whether settings were reset.
	 */
	private function process_reset() {
		$tab        = isset( $_POST['wpdevart_ceo_tab'] ) ? sanitize_key( wp_unslash( $_POST['wpdevart_ceo_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the callers.
		$all_fields = $this->get_fields();

		if ( ! isset( $all_fields[ $tab ] ) ) {
			return false;
		}

		$settings = get_option( 'wpdevart_ceo_settings', array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		foreach ( $all_fields[ $tab ] as $field ) {
			// Stored option holds overrides only; removing the key restores
			// the (translated, filterable) default.
			unset( $settings[ $field['id'] ] );
		}

		update_option( 'wpdevart_ceo_settings', $settings );
		wpdevart_ceo_flush_settings_cache();

		$this->saved( $tab, $settings );

		return true;
	}

	/**
	 * Bookkeeping after a tab was saved or reset.
	 *
	 * @param string $tab      Tab id.
	 * @param array  $settings Stored overrides after the change.
	 */
	private function saved( $tab, $settings ) {
		/**
		 * Fires after a settings tab was saved or reset. Since API level 2 it
		 * also fires after wpdevart_ceo_update_settings() stored values from
		 * code, with a context such as import or wizard in place of the tab
		 * id: listeners must accept ids that are not tabs.
		 *
		 * @param string $tab      Tab id (or the context of wpdevart_ceo_update_settings()).
		 * @param array  $settings The stored overrides after the change.
		 */
		do_action( 'wpdevart_ceo_settings_saved', $tab, $settings );
	}

	/**
	 * One-time pointer to the settings screen after the first activation,
	 * on the Plugins screen or the plugin's own screen only.
	 */
	public function activation_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ( 'plugins' !== $screen->id && self::SCREEN !== $screen->id ) ) {
			return;
		}

		if ( ! get_transient( 'wpdevart_ceo_activation_notice' ) || ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			return;
		}

		delete_transient( 'wpdevart_ceo_activation_notice' );

		echo '<div class="notice notice-success is-dismissible"><p>';
		printf(
			/* translators: %s: settings page URL. */
			wp_kses_post( __( '<strong>WpDevArt: Cancel & Edit Orders for WooCommerce</strong> is ready, in test mode: only shop managers see the Change and Cancel buttons until you go live. Choose how long customers can change their orders under <a href="%s">Cancel/Edit Orders → Settings</a>.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			esc_url( self::page_url() )
		);
		echo '</p></div>';
	}

	/**
	 * Notices queued by actions that redirect (going live, promise edits),
	 * printed on every admin screen: order actions land on WooCommerce's
	 * screens.
	 */
	public function queued_notices() {
		foreach ( wpdevart_ceo_take_notices() as $notice ) {
			$type = isset( $notice['type'] ) && in_array( $notice['type'], array( 'success', 'warning', 'error', 'info' ), true ) ? $notice['type'] : 'info';

			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>';
			echo esc_html( isset( $notice['message'] ) ? (string) $notice['message'] : '' );

			if ( ! empty( $notice['link_url'] ) && ! empty( $notice['link_text'] ) ) {
				echo ' <a href="' . esc_url( $notice['link_url'] ) . '">' . esc_html( $notice['link_text'] ) . '</a>';
			}

			echo '</p></div>';
		}
	}

	/**
	 * One dismissible review request, on the settings screen only, a week
	 * after the first change or cancellation a customer made, until dismissed.
	 */
	public function review_notice() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) || ! self::is_settings_screen() ) {
			return;
		}

		$milestones = wpdevart_ceo_get_milestones();

		if ( empty( $milestones['first_customer_change'] ) || time() - (int) $milestones['first_customer_change'] < WEEK_IN_SECONDS ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), self::REVIEW_META, true ) ) {
			return;
		}
		?>
		<div id="wpdevart-ceo-review" class="notice notice-info is-dismissible wpdevart-ceo-review" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wpdevart_ceo_dismiss_review' ) ); ?>">
			<p>
				<strong><?php esc_html_e( 'Your customers have been changing and cancelling their own orders for a week.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></strong>
				<?php esc_html_e( 'If WpDevArt: Cancel & Edit Orders for WooCommerce helps your store, a short review on wordpress.org helps other store owners find it.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>
			</p>
			<p>
				<a class="button button-primary wpdevart-ceo-review__rate" href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span></a>
				<button type="button" class="button-link wpdevart-ceo-review__dismiss"><?php esc_html_e( 'No, thanks', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
			</p>
		</div>
		<?php
		// The notice also shows on WooCommerce's orders screen, where the
		// settings script is not loaded, so the dismiss call is inline.
		wp_print_inline_script_tag(
			'(function(){var n=document.getElementById("wpdevart-ceo-review");if(!n||!window.fetch||!window.FormData){return;}var sent=false;function dismiss(){if(sent){return;}sent=true;var d=new FormData();d.append("action","wpdevart_ceo_dismiss_review");d.append("nonce",n.getAttribute("data-nonce"));window.fetch(window.ajaxurl,{method:"POST",credentials:"same-origin",body:d});}n.addEventListener("click",function(e){var t=e.target;if(!t||!t.closest){return;}if(t.closest(".wpdevart-ceo-review__dismiss")){e.preventDefault();dismiss();n.parentNode&&n.parentNode.removeChild(n);}else if(t.closest(".notice-dismiss")||t.closest(".wpdevart-ceo-review__rate")){dismiss();}});})();'
		);
	}

	/**
	 * Register the top-level menu and its submenus.
	 */
	public function add_menu() {
		$cap = wpdevart_ceo_capability( 'settings' );

		// String position just after the other WpDevArt plugins (56-58.999995)
		// and above core's separator at 59 (WordPress orders menu keys
		// naturally).
		add_menu_page(
			__( 'WpDevArt — Cancel & Edit Orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Cancel/Edit Orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$cap,
			self::PAGE,
			array( $this, 'render_page' ),
			'dashicons-edit-page',
			'58.9999976'
		);

		// Rename the auto-created first submenu entry.
		add_submenu_page(
			self::PAGE,
			__( 'Settings', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Settings', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$cap,
			self::PAGE,
			array( $this, 'render_page' )
		);

		$this->featured_hooks = array();

		$this->featured_hooks[] = add_submenu_page(
			self::PAGE,
			__( 'Featured Themes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Featured Themes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$cap,
			'wpdevart-ceo-featured-themes',
			array( $this, 'render_featured_themes' )
		);

		$this->featured_hooks[] = add_submenu_page(
			self::PAGE,
			__( 'Featured Plugins', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Featured Plugins', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$cap,
			'wpdevart-ceo-featured-plugins',
			array( $this, 'render_featured_plugins' )
		);

		$this->featured_hooks = array_values( array_filter( $this->featured_hooks ) );

		// The last entry is a direct external link: register it as a regular
		// submenu, then swap the page slug for the target URL — WordPress
		// renders such entries as plain links.
		add_submenu_page(
			self::PAGE,
			__( 'Support or Any Ideas?', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Support or Any Ideas?', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$cap,
			'wpdevart-ceo-support',
			'__return_null'
		);

		global $submenu;

		if ( isset( $submenu[ self::PAGE ] ) ) {
			foreach ( $submenu[ self::PAGE ] as $index => $item ) {
				if ( 'wpdevart-ceo-support' === $item[2] ) {
					$submenu[ self::PAGE ][ $index ][2] = self::SUPPORT_URL; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- converts the promo submenu entry into an external link (accepted pattern).
				}
			}
		}
	}

	/**
	 * Header band of the plugin screens: logo, title, Get Premium, Get
	 * Support and page actions.
	 *
	 * @param string $title   Visible title (an h2; the screen-reader h1 comes first in .wrap).
	 * @param array  $actions Buttons: label, url (links) or form (submit buttons), style primary|ghost, optional class.
	 */
	public static function render_header( $title, $actions = array() ) {
		?>
		<header class="wpdevart-ceo-a-header">
			<div class="wpdevart-ceo-a-header__brand">
				<span class="wpdevart-ceo-a-logo" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'edit' ), wpdevart_ceo_kses_icon() ); ?></span>
				<div class="wpdevart-ceo-a-header__title">
					<h2><?php echo esc_html( $title ); ?></h2>
					<?php if ( ! wpdevart_ceo_is_premium_active() ) : // The premium add-on is not installed — offer it. ?>
						<a class="wpdevart-ceo-a-btn wpdevart-ceo-a-btn--primary wpdevart-ceo-a-btn--premium" href="<?php echo esc_url( self::PREMIUM_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Premium', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span></a>
					<?php endif; ?>
				</div>
			</div>
			<div class="wpdevart-ceo-a-header__actions">
				<a class="wpdevart-ceo-a-btn wpdevart-ceo-a-btn--ghost" href="<?php echo esc_url( self::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Support', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span></a>
				<?php foreach ( (array) $actions as $action ) : ?>
					<?php $class = 'wpdevart-ceo-a-btn wpdevart-ceo-a-btn--' . ( isset( $action['style'] ) && 'ghost' === $action['style'] ? 'ghost' : 'primary' ) . ( ! empty( $action['class'] ) ? ' ' . $action['class'] : '' ); ?>
					<?php if ( ! empty( $action['form'] ) ) : ?>
						<button type="submit" form="<?php echo esc_attr( $action['form'] ); ?>" class="<?php echo esc_attr( $class ); ?>"<?php echo ! empty( $action['name'] ) ? ' name="' . esc_attr( $action['name'] ) . '" value="1"' : ''; ?>><?php echo esc_html( $action['label'] ); ?></button>
					<?php elseif ( ! empty( $action['url'] ) ) : ?>
						<a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $action['url'] ); ?>"><?php echo esc_html( $action['label'] ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
		</header>
		<?php
	}

	/**
	 * Featured Themes page: WpDevArt theme cards with a hover description.
	 * Same list as Duplicate & Repeat Orders.
	 */
	public function render_featured_themes() {
		$base = WPDEVART_CEO_PLUGIN_URL . 'assets/images/featured-themes/';

		$themes = array(
			array(
				'image'       => 'tistore.jpg',
				'url'         => 'https://wpdevart.com/tistore-best-ecommerce-theme-for-wordpress/',
				'title'       => 'TiStore',
				'description' => __( 'TiStore is one of the best eCommerce WordPress themes that is fully integrated with WooCommerce.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'fitnesswda.jpg',
				'url'         => 'https://wpdevart.com/wordpress-fitness-gym-theme/',
				'title'       => 'Fitness and Gym WDA',
				'description' => __( 'Fitness and Gym WDA is a dynamic and visually striking theme designed for fitness businesses.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'jevstore.jpg',
				'url'         => 'https://wpdevart.com/jewstore-best-wordpress-jewelry-store-theme/',
				'title'       => 'JewStore',
				'description' => __( 'JewStore is a WordPress WooCommerce theme designed for jewelry stores and blogs.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'authorwriter.jpg',
				'url'         => 'https://wpdevart.com/wordpress-author-writer-theme/',
				'title'       => 'Author: Writer WDA',
				'description' => __( 'The theme is designed for authors, writers, literary professionals, and publishing-related websites.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'carrental.jpg',
				'url'         => 'https://wpdevart.com/wordpress-car-rental-theme/',
				'title'       => 'Car Rental WDA',
				'description' => __( 'The WordPress Car Rental WDA theme is designed specifically for car rental services.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'coffeeshop.jpg',
				'url'         => 'https://wpdevart.com/wordpress-coffee-shop-cafe-theme/',
				'title'       => 'Coffee Shop',
				'description' => __( 'It is a responsive and user-friendly theme designed specifically for coffee shop or cafe websites.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'weddingplanner.jpg',
				'url'         => 'https://wpdevart.com/wordpress-wedding-planner-theme/',
				'title'       => 'Wedding Planner',
				'description' => __( 'Wedding Planner is a responsive WordPress theme that is fully integrated with WooCommerce.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'astrostar.jpg',
				'url'         => 'https://wpdevart.com/astrostar-wordpress-astrology-theme/',
				'title'       => 'AstroStar',
				'description' => __( 'AstroStar is one of the best and well-designed WordPress astrology themes.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'electrostore.jpg',
				'url'         => 'https://wpdevart.com/wordpress-electronics-store-electro-theme/',
				'title'       => 'ElectroStore',
				'description' => __( 'This is a responsive and WooCommerce-ready electronic store theme.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'fashionshop.jpg',
				'url'         => 'https://wpdevart.com/wordpress-fashion-shop-theme/',
				'title'       => 'Fashion Shop',
				'description' => __( 'The Fashion Shop is one of the best responsive WordPress WooCommerce themes for creating a fashion store website.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'clothing.jpg',
				'url'         => 'https://wpdevart.com/wordpress-clothing-theme/',
				'title'       => 'Clothing',
				'description' => __( 'The Clothing WordPress theme is one of the best responsive eCommerce themes available for WordPress.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'life-coach.jpg',
				'url'         => 'https://wpdevart.com/wordpress-life-coach-coaching-theme/',
				'title'       => 'Life Coach: Coaching WDA',
				'description' => __( 'Life Coach: Coaching WDA is a modern, professional, and feature-rich WordPress theme.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
		);

		$this->render_featured_grid( __( 'Featured Themes', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $base, $themes, __( 'Check Theme', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'https://wpdevart.com/wordpress-themes/', __( 'Check All Themes', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
	}

	/**
	 * Featured Plugins page: WpDevArt plugin promo cards, the same list as
	 * other WpDevArt WooCommerce plugins.
	 */
	public function render_featured_plugins() {
		$base = WPDEVART_CEO_PLUGIN_URL . 'assets/images/featured-plugins/';

		$plugins = array(
			array(
				'image'       => 'wishlist-quick-view.jpg',
				'url'         => 'https://wpdevart.com/woocommerce-wishlist-quick-view-plugin',
				'title'       => 'Woo Wishlist & Quick View',
				'description' => __( 'WooCommerce Wishlist and Quick View plugin is a must-have tool for any online store.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'ai-schema-geo.jpg',
				'url'         => 'https://wpdevart.com/woocommerce-ai-schema-geo-plugin/',
				'title'       => 'Woo AI Schema & GEO',
				'description' => __( 'The AI Schema & GEO is a powerful tool for improving your site’s visibility in AI-powered search.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'pre-order-wpdevart.jpg',
				'url'         => 'https://wpdevart.com/woocommerce-pre-order-plugin-with-deposits',
				'title'       => 'WooCommerce Pre-Order',
				'description' => __( 'This plugin allows you to turn any product into a pre-order item with a release date and countdown.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'duplicate-orders.jpg',
				'url'         => 'https://wpdevart.com/duplicate-repeat-orders-for-woocommerce',
				'title'       => 'Duplicate & Repeat Orders',
				'description' => __( 'This WooCommerce plugin is a great solution for duplicating, recurring, and B2B quick orders.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'coming.jpg',
				'url'         => 'https://wpdevart.com/wordpress-coming-soon-plugin/',
				'title'       => 'Coming soon',
				'description' => __( 'The plugin is an awesome tool to show your visitors that you are working on your website to make it better.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'pricing.jpg',
				'url'         => 'https://wpdevart.com/wordpress-pricing-table-plugin/',
				'title'       => 'WordPress Pricing Table',
				'description' => __( 'WordPress Pricing Table plugin is a nice tool for creating beautiful pricing tables.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'chart.jpg',
				'url'         => 'https://wpdevart.com/wordpress-organization-chart-plugin/',
				'title'       => 'WordPress Organization Chart',
				'description' => __( 'The plugin is a great tool for adding organizational charts to your WordPress websites.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			array(
				'image'       => 'gallery.jpg',
				'url'         => 'https://wpdevart.com/wordpress-gallery-plugin',
				'title'       => 'WordPress Gallery plugin',
				'description' => __( 'Gallery plugin is a useful tool that will help you to create Galleries and Albums.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
		);

		$this->render_featured_grid( __( 'Featured Plugins', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $base, $plugins, __( 'Check Plugin', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'https://wpdevart.com/wordpress-plugins/', __( 'Check All Plugins', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
	}

	/**
	 * Shared card grid for the Featured pages.
	 *
	 * @param string $title     Page title.
	 * @param string $base      Image base URL.
	 * @param array  $items     Cards: image, url, title, description.
	 * @param string $cta       Card button label.
	 * @param string $all_url   Footer link URL.
	 * @param string $all_label Footer link label.
	 */
	private function render_featured_grid( $title, $base, $items, $cta, $all_url, $all_label ) {
		$new_tab = __( '(opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		echo '<div class="wpdevart-ceo-ftm">';
		echo '<h1 class="wpdevart-ceo-ftm__title">' . esc_html( $title ) . '</h1>';
		echo '<div class="wpdevart-ceo-ftm__grid">';

		foreach ( $items as $item ) {
			/* translators: 1: button text ("Check Theme" or "Check Plugin"), 2: name of the theme or plugin. */
			$label = sprintf( __( '%1$s: %2$s (opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $cta, $item['title'] );

			echo '<div class="wpdevart-ceo-ftm__card">';
			// Decorative: the card's heading names it.
			echo '<div class="wpdevart-ceo-ftm__img"><img src="' . esc_url( $base . $item['image'] ) . '" alt=""></div>';
			echo '<div class="wpdevart-ceo-ftm__desc">' . esc_html( $item['description'] ) . '</div>';
			echo '<div class="wpdevart-ceo-ftm__namebar">';
			echo '<h2 class="wpdevart-ceo-ftm__name">' . esc_html( $item['title'] ) . '</h2>';
			echo '<div class="wpdevart-ceo-ftm__actions"><a target="_blank" rel="noopener" class="button button-primary" href="' . esc_url( $item['url'] ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( $cta ) . '</a></div>';
			echo '</div></div>';
		}

		echo '</div>';
		echo '<div class="wpdevart-ceo-ftm__footer"><a target="_blank" rel="noopener" class="button button-primary" href="' . esc_url( $all_url ) . '">' . esc_html( $all_label ) . '<span class="screen-reader-text"> ' . esc_html( $new_tab ) . '</span></a></div>';
		echo '</div>';
	}

	/**
	 * Settings tabs ('premium' always exists and stays last in free).
	 *
	 * @return array Tab labels keyed by tab id.
	 */
	private function get_tabs() {
		/**
		 * Filter the settings screen tabs.
		 *
		 * @param array $tabs Tab labels keyed by tab id.
		 */
		$tabs = apply_filters( 'wpdevart_ceo_settings_tabs', WPDEVART_CEO_Settings_Schema::tabs() );

		return is_array( $tabs ) ? $tabs : WPDEVART_CEO_Settings_Schema::tabs();
	}

	/**
	 * Field definitions grouped by tab (the screen's view of
	 * registered_fields()).
	 *
	 * @return array
	 */
	private function get_fields() {
		return self::registered_fields();
	}

	/**
	 * The filtered settings field registry, grouped by tab id: every field
	 * with at least an id and a type, its title defaulting to its id. Static
	 * and free of screen state, so it works in every context (the class file
	 * is loaded on every request; settings import, setup wizard). API level 2.
	 *
	 * @return array Tab id => list of field definitions.
	 */
	public static function registered_fields() {
		/**
		 * Filter the settings fields, grouped by tab id.
		 *
		 * Add-ons injecting fields must also add matching defaults via the
		 * wpdevart_ceo_default_settings filter.
		 *
		 * @param array $fields Field definitions grouped by tab.
		 */
		$fields = apply_filters( 'wpdevart_ceo_settings_fields', WPDEVART_CEO_Settings_Schema::fields() );
		$clean  = array();

		foreach ( is_array( $fields ) ? $fields : array() as $tab => $tab_fields ) {
			$clean[ $tab ] = array();

			foreach ( (array) $tab_fields as $field ) {
				// A field needs at least an id and a type to render and save.
				if ( is_array( $field ) && ! empty( $field['id'] ) && ! empty( $field['type'] ) ) {
					$field['title']  = isset( $field['title'] ) ? (string) $field['title'] : (string) $field['id'];
					$clean[ $tab ][] = $field;
				}
			}
		}

		return $clean;
	}

	/**
	 * Sanitize raw setting values exactly like a save of the settings screen,
	 * without storing anything (settings import previews, setup wizard; API
	 * level 2). Each value whose id is a registered field — of $tab, or of
	 * every tab when $tab is '' — goes through the screen's type switch and
	 * the wpdevart_ceo_sanitize_field_{type} filters; ids that are not
	 * registered fields are dropped. Values equal to their default are kept
	 * here (wpdevart_ceo_update_settings() drops them when storing).
	 *
	 * @param array  $raw Setting id => raw value (unslashed).
	 * @param string $tab Tab id; '' = every tab.
	 * @return array Setting id => sanitized value, for the registered ids found in $raw.
	 */
	public static function sanitize_values( array $raw, $tab = '' ) {
		$all   = self::registered_fields();
		$tab   = is_scalar( $tab ) ? (string) $tab : '';
		$clean = array();

		if ( '' !== $tab && ! isset( $all[ $tab ] ) ) {
			return $clean;
		}

		$groups   = '' === $tab ? $all : array( $tab => $all[ $tab ] );
		$defaults = wpdevart_ceo_default_settings();

		foreach ( $groups as $tab_fields ) {
			foreach ( $tab_fields as $field ) {
				$id = (string) $field['id'];

				if ( ! array_key_exists( $id, $raw ) || array_key_exists( $id, $clean ) ) {
					continue;
				}

				$clean[ $id ] = self::sanitize_field( $field, $raw, $defaults );
			}
		}

		return $clean;
	}

	/**
	 * Section titles per tab, in display order.
	 *
	 * @param string $tab Tab id.
	 * @return array Section titles keyed by section id.
	 */
	private function get_sections( $tab ) {
		/**
		 * Filter the settings sections of a tab.
		 *
		 * @param array  $sections Section titles keyed by section id.
		 * @param string $tab      Tab id.
		 */
		$sections = apply_filters( 'wpdevart_ceo_settings_sections', WPDEVART_CEO_Settings_Schema::sections( $tab ), $tab );

		return is_array( $sections ) ? $sections : array();
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		$this->maybe_save();

		$tabs        = $this->get_tabs();
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector on a capability-checked screen.

		if ( ! isset( $tabs[ $current_tab ] ) ) {
			$current_tab = 'general';
		}

		$fields   = $this->get_fields();
		$settings = wpdevart_ceo_get_settings();
		$sections = $this->get_sections( $current_tab );
		$grouped  = array();

		foreach ( isset( $fields[ $current_tab ] ) ? $fields[ $current_tab ] : array() as $field ) {
			$section = ! empty( $field['section'] ) ? (string) $field['section'] : 'other';

			$grouped[ $section ][] = $field;
		}

		foreach ( array_keys( $grouped ) as $section_id ) {
			if ( ! isset( $sections[ $section_id ] ) ) {
				$sections[ $section_id ] = __( 'Other', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			}
		}

		$has_form = ! empty( $grouped );
		$actions  = $has_form ? array(
			array(
				'label' => __( 'Save Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'form'  => 'wpdevart-ceo-a-form',
				'class' => 'wpdevart-ceo-a-save',
			),
		) : array();
		?>
		<div class="wrap wpdevart-ceo-settings-wrap wpdevart-ceo-a-wrap">
			<?php
			// Core's common.js relocates admin notices to sit after the first
			// `.wrap h1` — this screen-reader heading is that anchor.
			?>
			<h1 class="screen-reader-text"><?php esc_html_e( 'Cancel and edit orders settings', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h1>
			<?php self::render_header( __( 'Cancel & Edit Orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $actions ); ?>

			<?php
			if ( function_exists( 'settings_errors' ) ) {
				settings_errors( 'wpdevart_ceo' );
			}
			?>

			<nav class="wpdevart-ceo-a-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
				<?php foreach ( $tabs as $tab_id => $tab_label ) : ?>
					<a href="<?php echo esc_url( self::page_url( (string) $tab_id ) ); ?>" class="<?php echo esc_attr( $current_tab === $tab_id ? 'is-active' : '' ); ?>"<?php echo $current_tab === $tab_id ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			// The getting-started checklist leads the General tab while steps
			// are left (a new store sees it first), and follows the form once
			// every step is done.
			$checklist_first = 'general' === $current_tab && $this->checklist_has_open_steps();

			if ( $checklist_first ) {
				$this->render_checklist( true );
			}

			if ( 'general' === $current_tab ) {
				$this->render_summary_card();
			}
			?>

			<?php if ( $has_form ) : ?>
				<?php // No action attribute: an empty one is invalid HTML, and an omitted one posts to this same screen. ?>
				<form method="post" id="wpdevart-ceo-a-form" class="wpdevart-ceo-a-card wpdevart-ceo-a-card--form">
					<?php wp_nonce_field( 'wpdevart_ceo_save_settings', 'wpdevart_ceo_nonce' ); ?>
					<input type="hidden" name="wpdevart_ceo_tab" value="<?php echo esc_attr( $current_tab ); ?>" />
					<input type="hidden" name="wpdevart_ceo_save" value="1" />

					<?php foreach ( $sections as $section_id => $section_title ) : ?>
						<?php
						if ( empty( $grouped[ $section_id ] ) ) {
							continue;
						}
						?>
						<section class="wpdevart-ceo-a-section">
							<h2 class="wpdevart-ceo-a-section__title"><?php echo esc_html( $section_title ); ?></h2>
							<?php
							foreach ( $grouped[ $section_id ] as $field ) {
								$this->render_row( $field, isset( $settings[ $field['id'] ] ) ? $settings[ $field['id'] ] : null );
							}
							?>
						</section>
					<?php endforeach; ?>

					<div class="wpdevart-ceo-a-savebar">
						<span class="wpdevart-ceo-a-savebar__status" role="status"></span>
						<button type="submit" name="wpdevart_ceo_reset" value="1" class="wpdevart-ceo-a-btn wpdevart-ceo-a-btn--ghost wpdevart-ceo-a-reset" formnovalidate><?php esc_html_e( 'Reset Defaults', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
						<button type="submit" class="wpdevart-ceo-a-btn wpdevart-ceo-a-btn--primary wpdevart-ceo-a-save"><?php esc_html_e( 'Save Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
					</div>
				</form>
			<?php endif; ?>

			<?php if ( 'general' === $current_tab ) : ?>
				<?php
				if ( ! $checklist_first ) {
					$this->render_checklist();
				}
				?>
			<?php elseif ( 'messages' === $current_tab ) : ?>
				<?php $this->render_placeholders_card(); ?>
			<?php elseif ( 'premium' === $current_tab && ! wpdevart_ceo_is_premium_active() ) : // The add-on is not installed — describe it. ?>
				<?php $this->render_premium_card(); ?>
			<?php endif; ?>

			<?php
			/**
			 * Fires at the end of a settings tab, after the form and the
			 * built-in cards. Add-ons and other modules print their own cards
			 * here.
			 *
			 * @param string $current_tab Tab id.
			 * @param bool   $has_form    Whether the tab rendered a settings form.
			 */
			do_action( 'wpdevart_ceo_settings_tab_content', $current_tab, $has_form );
			?>
		</div>
		<?php
	}

	/**
	 * Render one settings row: title + description on the left, control on
	 * the right, with the data-requires dependency attribute.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Current value.
	 */
	private function render_row( $field, $value ) {
		$requires = ! empty( $field['requires'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $field['requires'] ) ) ) : array();
		$classes  = array( 'wpdevart-ceo-a-field', 'wpdevart-ceo-a-field--' . sanitize_html_class( $field['type'] ) );

		if ( 'checkbox' === $field['type'] ) {
			$classes[] = 'wpdevart-ceo-a-field--toggle';
		}

		if ( ! empty( $field['wide'] ) ) {
			$classes[] = 'wpdevart-ceo-a-field--wide';
		}

		$desc = isset( $field['desc'] ) ? (string) $field['desc'] : '';

		// A group of controls is named by the title (aria-labelledby); a
		// label can only point to a single control.
		$labels_control = empty( $field['group'] ) && ! in_array( $field['type'], array( 'multicheck' ), true );
		?>
		<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"<?php echo $requires ? ' data-requires="' . esc_attr( implode( ',', array_unique( $requires ) ) ) . '"' : ''; ?>>
			<?php // Tells the save handler which fields this form carried, so a form rendered before an add-on registered its fields cannot reset them. ?>
			<input type="hidden" name="wpdevart_ceo_rendered[]" value="<?php echo esc_attr( $field['id'] ); ?>" />
			<div class="wpdevart-ceo-a-field__desc">
				<label id="wpdevart-ceo-field-<?php echo esc_attr( $field['id'] ); ?>-title"<?php echo $labels_control ? ' for="wpdevart-ceo-field-' . esc_attr( $field['id'] ) . '"' : ''; ?>><?php echo esc_html( $field['title'] ); ?></label>
				<?php if ( '' !== $desc ) : ?>
					<p><?php echo esc_html( $desc ); ?></p>
				<?php endif; ?>
			</div>
			<div class="wpdevart-ceo-a-field__control">
				<?php $this->render_field( $field, $value ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Whether the getting-started checklist still has a step to do.
	 *
	 * @return bool
	 */
	private function checklist_has_open_steps() {
		foreach ( $this->get_checklist_items() as $item ) {
			if ( empty( $item['done'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * General tab: the getting-started checklist.
	 *
	 * @param bool $first Whether it is printed above the settings form (while steps are left).
	 */
	public function render_checklist( $first = false ) {
		$items = $this->get_checklist_items();

		if ( ! $items ) {
			return;
		}

		$done = 0;

		foreach ( $items as $item ) {
			if ( ! empty( $item['done'] ) ) {
				++$done;
			}
		}
		?>
		<aside class="wpdevart-ceo-a-card wpdevart-ceo-a-help wpdevart-ceo-a-checklist<?php echo $first ? ' wpdevart-ceo-a-checklist--first' : ''; ?>">
			<h2>
				<?php esc_html_e( 'Getting started', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>
				<span class="wpdevart-ceo-a-checklist__progress">
					<?php
					printf(
						/* translators: 1: number of finished steps, 2: number of steps. */
						esc_html__( '%1$s of %2$s done', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						esc_html( number_format_i18n( $done ) ),
						esc_html( number_format_i18n( count( $items ) ) )
					);
					?>
				</span>
			</h2>
			<p><?php esc_html_e( 'A few steps from installing the plugin to customers who fix their own orders.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<ul class="wpdevart-ceo-a-status__list">
				<?php foreach ( $items as $item ) : ?>
					<li class="wpdevart-ceo-a-status__row <?php echo esc_attr( ! empty( $item['done'] ) ? 'is-ok' : 'is-warn' ); ?>" data-item="<?php echo esc_attr( isset( $item['id'] ) ? (string) $item['id'] : '' ); ?>">
						<span class="wpdevart-ceo-a-status__dot" aria-hidden="true"></span>
						<span class="wpdevart-ceo-a-status__label">
							<?php echo esc_html( isset( $item['label'] ) ? (string) $item['label'] : '' ); ?>
							<span class="screen-reader-text"><?php echo ! empty( $item['done'] ) ? esc_html__( '(done)', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : esc_html__( '(to do)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span>
						</span>
						<span class="wpdevart-ceo-a-status__value">
							<?php if ( ! empty( $item['url'] ) && ! empty( $item['action'] ) ) : ?>
								<a href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['action'] ); ?></a>
							<?php endif; ?>
							<?php if ( ! empty( $item['secondary_url'] ) && ! empty( $item['secondary_action'] ) ) : ?>
								<a href="<?php echo esc_url( $item['secondary_url'] ); ?>"><?php echo esc_html( $item['secondary_action'] ); ?></a>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
		</aside>
		<?php
	}

	/**
	 * Items of the getting-started checklist.
	 *
	 * Each item: id, label, done (bool), url and action (the link and its
	 * text; empty when there is nothing to do).
	 *
	 * @return array
	 */
	public function get_checklist_items() {
		$milestones = wpdevart_ceo_get_milestones();
		$items      = array();

		// 1. The time to change.
		$items[] = array(
			'id'     => 'window',
			'label'  => __( 'Choose how long customers can change or cancel their orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'done'   => ! empty( $milestones['settings_saved'] ),
			'url'    => empty( $milestones['settings_saved'] ) ? self::page_url( 'general' ) . '#wpdevart-ceo-a-form' : '',
			'action' => empty( $milestones['settings_saved'] ) ? __( 'Check and save', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : '',
		);

		// 2. How cancellations of paid orders work.
		$items[] = array(
			'id'     => 'cancel',
			'label'  => __( 'Decide how paid orders are cancelled: requests you approve, or instant refunds', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'done'   => ! empty( $milestones['cancel_reviewed'] ),
			'url'    => self::page_url( 'cancel' ),
			'action' => __( 'Cancellation settings', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);

		// 3. A test change.
		$account = function_exists( 'wc_get_account_endpoint_url' ) ? (string) wc_get_account_endpoint_url( 'orders' ) : '';

		$items[] = array(
			'id'     => 'test',
			'label'  => __( 'Place a test order and change or cancel it from My Account', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'done'   => ! empty( $milestones['first_change'] ),
			'url'    => empty( $milestones['first_change'] ) ? $account : '',
			'action' => empty( $milestones['first_change'] ) ? __( 'Open My Account', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : '',
		);

		// 4. Go live.
		$live = ! wpdevart_ceo_is_preview();

		$items[] = array(
			'id'     => 'live',
			'label'  => __( 'Show the Change and Cancel buttons to every customer', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'done'   => $live,
			'url'    => $live ? '' : wp_nonce_url( admin_url( 'admin-post.php?action=wpdevart_ceo_go_live' ), 'wpdevart_ceo_go_live' ),
			'action' => $live ? '' : __( 'Go live', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);

		/**
		 * Filter the items of the getting-started checklist on the General tab.
		 *
		 * @param array $items Items: id, label, done (bool), url, action (link text).
		 */
		$items = apply_filters( 'wpdevart_ceo_checklist_items', $items );

		return is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();
	}

	/**
	 * General tab: what customers did in the last 30 days.
	 */
	private function render_summary_card() {
		if ( ! class_exists( 'WPDEVART_CEO_Stats' ) ) {
			return;
		}

		$summary = WPDEVART_CEO_Stats::summary( 30 );
		$tiles   = array(
			array( __( 'Orders changed', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $summary['changed'] ) ),
			array( __( 'Orders cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $summary['cancelled'] ) ),
			array( __( 'Items cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $summary['items_cancelled'] ) ),
			array( __( 'Refunded', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wp_strip_all_tags( wc_price( $summary['refunded'] ) ) ),
			array( __( 'Differences paid', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wp_strip_all_tags( wc_price( $summary['collected'] ) ) ),
			array( __( 'Support emails saved', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $summary['self_service'] ) ),
		);
		?>
		<aside class="wpdevart-ceo-a-card wpdevart-ceo-a-help wpdevart-ceo-a-summary" aria-labelledby="wpdevart-ceo-a-summary-title">
			<h2 id="wpdevart-ceo-a-summary-title"><?php esc_html_e( 'Last 30 days', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
			<ul class="wpdevart-ceo-a-summary__tiles">
				<?php foreach ( $tiles as $tile ) : ?>
					<li><span class="wpdevart-ceo-a-summary__value"><?php echo esc_html( $tile[1] ); ?></span><span class="wpdevart-ceo-a-summary__label"><?php echo esc_html( $tile[0] ); ?></span></li>
				<?php endforeach; ?>
			</ul>
			<p class="wpdevart-ceo-a-summary__note">
				<?php
				if ( $summary['other_currencies'] ) {
					esc_html_e( 'Amounts are in your store currency; orders paid in other currencies are counted but not added up.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
					echo ' ';
				}

				esc_html_e( '"Support emails saved" counts the changes, cancellations and requests customers made themselves.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				?>
			</p>
		</aside>
		<?php
	}

	/**
	 * Messages tab: the placeholders as copy chips.
	 */
	private function render_placeholders_card() {
		$placeholders = array(
			'{time_left}'    => __( 'Time left to change the order: 47 min, 3 h 10 min', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'{deadline}'     => __( 'When the time to change ends: 14 Nov, 16:30', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'{amount}'       => __( 'The difference to pay, or the amount refunded in "Order cancelled" and "Order changed" (when nothing is refunded, their default text shows instead)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'{order_number}' => __( 'The order number', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
		?>
		<aside class="wpdevart-ceo-a-card wpdevart-ceo-a-help">
			<h2><?php esc_html_e( 'Placeholders', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Use these in the messages above. Translation plugins such as WPML and Polylang can translate your messages.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<ul class="wpdevart-ceo-a-placeholders">
				<?php foreach ( $placeholders as $placeholder => $meaning ) : ?>
					<li>
						<span class="wpdevart-ceo-a-chip">
							<code><?php echo esc_html( $placeholder ); ?></code>
							<button type="button" class="wpdevart-ceo-a-copy" data-copy="<?php echo esc_attr( $placeholder ); ?>"><?php esc_html_e( 'Copy', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
						</span>
						<span><?php echo esc_html( $meaning ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<h2 class="wpdevart-ceo-a-help__subtitle"><?php esc_html_e( 'Template override', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: theme folder, 2: template file path. */
					esc_html__( 'The markup of the buttons and the change page can be changed by copying the plugin\'s templates to %1$s, for example %2$s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'<code>your-theme/wpdevart-cancel-edit-orders-for-woocommerce/</code>',
					'<code>your-theme/wpdevart-cancel-edit-orders-for-woocommerce/order-actions.php</code>'
				);
				?>
			</p>
		</aside>
		<?php
	}

	/**
	 * Premium tab: what the add-on adds. No disabled ghost fields.
	 */
	private function render_premium_card() {
		$features = array(
			array( __( 'Add products to an order', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Customers add more products to the order they already placed, shipped in the same parcel.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Suggested products while editing', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Up-sells, cross-sells or your own picks on the change page, with an optional discount for adding now.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( '"Add to your order" offers', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'A one-click offer on the thank-you page and in the confirmation email, added to the order already placed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Save the cancellation', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Offer a discount, a size swap, an address fix or store credit before the customer cancels.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Store credit with a bonus', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Customers choose money back or store credit, for example 110% of the amount.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Cancellation and restocking fees', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'A fixed or percentage fee that can rise with time since the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Charge the saved card', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Stripe and WooPayments charge the difference to the card used at checkout, with no pay link.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Reminders for unpaid differences', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Reminder emails, then the change is reversed if it stays unpaid.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Changes open until your dispatch cut-off', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Changes stay open until your daily packing time, skipping weekends and holidays.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Rules', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Different times and permissions by customer role, payment, shipping, order total, product and country.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Address changes with new shipping and tax', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Shipping and tax are worked out again for the new address, and the difference is charged or refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Change or upgrade the shipping method', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Customers upgrade to express or switch to local pickup.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Swap for a different product', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Replace an item with another product from groups you allow.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Apply a forgotten coupon', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'The discount is refunded to the customer.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Ask for any other change', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'A free-text request for changes the plugin cannot make by itself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Edit paid orders yourself', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Change items and addresses on paid orders from the order screen, with refunds and pay links handled for you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Payment method overview', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'See which payment methods refund automatically and which can charge a saved card.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Refund rules', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Choose how shipping, coupons and free-shipping minimums are handled after a change.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Multi-currency stores', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Swaps, extra units and new products priced in the order\'s currency through WPML, CURCY, Aelia or WooPayments.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'Reports, activity log and webhooks', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'Cancellation reasons, saved sales, products often swapped, a searchable log, and webhooks for your warehouse.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
			array( __( 'EU withdrawal', 'wpdevart-cancel-edit-orders-for-woocommerce' ), __( 'A link to the right withdrawal form, and withdrawals processed with automatic refunds.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
		);
		?>
		<div class="wpdevart-ceo-a-card wpdevart-ceo-a-premium">
			<h2><?php esc_html_e( 'WpDevArt: Cancel & Edit Orders for WooCommerce Premium', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Everything in the free plugin stays free and fully working. The premium add-on adds the features that bring in more sales and save more time.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<ul class="wpdevart-ceo-a-premium__list">
				<?php foreach ( $features as $feature ) : ?>
					<li><strong><?php echo esc_html( $feature[0] ); ?></strong><span><?php echo esc_html( $feature[1] ); ?></span></li>
				<?php endforeach; ?>
			</ul>
			<a class="wpdevart-ceo-a-btn wpdevart-ceo-a-btn--primary" href="<?php echo esc_url( self::PREMIUM_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more about Premium', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span></a>
		</div>
		<?php
	}

	/**
	 * Persist submitted settings for the posted tab (non-JS fallback path).
	 */
	private function maybe_save() {
		if ( ! empty( $_POST['wpdevart_ceo_reset'] ) ) {
			check_admin_referer( 'wpdevart_ceo_save_settings', 'wpdevart_ceo_nonce' );

			if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
				wp_die( esc_html__( 'You do not have permission to change these settings.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 403 ) );
			}

			if ( $this->process_reset() && function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'wpdevart_ceo', 'wpdevart_ceo_reset', esc_html__( 'Default settings restored for this tab.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'success' );
			}

			return;
		}

		if ( empty( $_POST['wpdevart_ceo_save'] ) ) {
			return;
		}

		check_admin_referer( 'wpdevart_ceo_save_settings', 'wpdevart_ceo_nonce' );

		if ( ! wpdevart_ceo_current_user_can( 'settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		if ( $this->process_save() && function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'wpdevart_ceo', 'wpdevart_ceo_saved', esc_html__( 'Settings saved.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'success' );
		}
	}

	/**
	 * Sanitize and store the posted tab's fields. Shared by the plain POST
	 * path and the AJAX endpoint (both nonce-checked before this runs).
	 *
	 * @return bool Whether settings were saved.
	 */
	private function process_save() {
		$tab        = isset( $_POST['wpdevart_ceo_tab'] ) ? sanitize_key( wp_unslash( $_POST['wpdevart_ceo_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the callers.
		$all_fields = $this->get_fields();

		if ( ! isset( $all_fields[ $tab ] ) ) {
			return false;
		}

		$posted   = isset( $_POST['wpdevart_ceo'] ) ? wp_unslash( (array) $_POST['wpdevart_ceo'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitized per field below, nonce verified by the callers.
		$settings = get_option( 'wpdevart_ceo_settings', array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$defaults = wpdevart_ceo_default_settings();

		// The ids the submitted form actually rendered. An unchecked checkbox
		// is simply absent from the request, so without this list a form
		// rendered before an add-on registered its fields (an open settings tab
		// saved after the add-on was activated) would store "no" for every
		// add-on checkbox it never showed. An empty list (older forms, tests)
		// saves every field of the tab.
		$rendered = isset( $_POST['wpdevart_ceo_rendered'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['wpdevart_ceo_rendered'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the callers.

		foreach ( $all_fields[ $tab ] as $field ) {
			$id = $field['id'];

			if ( $rendered && ! in_array( $id, $rendered, true ) ) {
				continue;
			}

			$value = self::sanitize_field( $field, $posted, $defaults );

			// The stored option holds overrides only. Text inputs post their
			// prefilled default back untouched; persisting it would freeze the
			// string in the saving admin's locale, so anything equal to the
			// default is dropped and keeps resolving (translated) at read time.
			if ( isset( $defaults[ $id ] ) && is_scalar( $value ) && is_scalar( $defaults[ $id ] ) && (string) $value === (string) $defaults[ $id ] ) {
				unset( $settings[ $id ] );
			} elseif ( isset( $defaults[ $id ] ) && is_array( $value ) && is_array( $defaults[ $id ] ) && $value === $defaults[ $id ] ) {
				unset( $settings[ $id ] );
			} else {
				$settings[ $id ] = $value;
			}
		}

		update_option( 'wpdevart_ceo_settings', $settings );
		wpdevart_ceo_flush_settings_cache();

		wpdevart_ceo_mark_milestone( 'settings_saved' );
		$this->saved( $tab, $settings );

		return true;
	}

	/**
	 * Sanitize a single field value by type (shared by the screen save and
	 * sanitize_values(), so both sanitize alike).
	 *
	 * @param array $field    Field definition.
	 * @param array $posted   Raw posted values.
	 * @param array $defaults Default settings.
	 * @return mixed
	 */
	private static function sanitize_field( $field, $posted, $defaults ) {
		$id       = $field['id'];
		$value    = isset( $posted[ $id ] ) ? $posted[ $id ] : null;
		$fallback = isset( $defaults[ $id ] ) ? $defaults[ $id ] : '';

		switch ( $field['type'] ) {
			case 'checkbox':
				return 'yes' === $value ? 'yes' : 'no';

			case 'text':
				$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';

				if ( '' === trim( $value ) ) {
					// Blank labels would produce empty buttons; fall back to the
					// default unless the field explicitly allows empty.
					return empty( $field['allow_empty'] ) ? $fallback : '';
				}

				return $value;

			case 'textarea':
				// Browsers post line breaks as CRLF; the defaults use LF, and a
				// value equal to its default must be recognised (it is not stored
				// and keeps following the site language).
				$value = is_scalar( $value ) ? sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", (string) $value ) ) : '';

				if ( '' === trim( $value ) ) {
					return empty( $field['allow_empty'] ) ? $fallback : '';
				}

				return $value;

			case 'select':
				return ( is_string( $value ) && isset( $field['options'][ $value ] ) ) ? $value : $fallback;

			case 'multicheck':
				$value = array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_string' ) );

				// Keep the registry's order and drop unknown values.
				return array_values( array_intersect( array_map( 'strval', array_keys( (array) $field['options'] ) ), $value ) );

			case 'color':
				$value = is_string( $value ) ? sanitize_hex_color( $value ) : '';

				return $value ? $value : $fallback;

			case 'number':
				$value = is_scalar( $value ) ? absint( $value ) : 0;

				if ( isset( $field['min'] ) ) {
					$value = max( (int) $field['min'], $value );
				}

				if ( isset( $field['max'] ) ) {
					$value = min( (int) $field['max'], $value );
				}

				return $value;

			case 'page':
				$value = is_scalar( $value ) ? absint( $value ) : 0;

				return ( $value && 'page' === get_post_type( $value ) ) ? $value : 0;

			case 'product_cats':
				return self::sanitize_category_ids( $value );
		}

		/**
		 * Filter the sanitized value of an unknown field type.
		 *
		 * Pairs with `wpdevart_ceo_render_field_{$type}` — add-ons registering
		 * custom field types MUST sanitize their raw value here.
		 *
		 * @param mixed $sanitized Sanitized value (the field default).
		 * @param mixed $value     Raw posted value.
		 * @param array $field     Field definition.
		 */
		return apply_filters( "wpdevart_ceo_sanitize_field_{$field['type']}", $fallback, $value, $field );
	}

	/**
	 * Keep only ids of existing product categories, in the posted order.
	 *
	 * @param mixed $raw Posted value (array of ids; the hidden empty entry included).
	 * @return int[]
	 */
	private static function sanitize_category_ids( $raw ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', array_filter( (array) $raw, 'is_scalar' ) ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		$existing = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'include'    => $ids,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $existing ) || ! is_array( $existing ) ) {
			return array();
		}

		$existing = array_map( 'intval', $existing );
		$kept     = array();

		foreach ( $ids as $id ) {
			if ( in_array( $id, $existing, true ) ) {
				$kept[] = $id;
			}
		}

		return $kept;
	}

	/**
	 * Product categories for the category picker: id => name with the
	 * parent path ("Clothing › Shirts"), sorted by that path.
	 *
	 * @return array
	 */
	private function category_options() {
		if ( null !== $this->category_options ) {
			return $this->category_options;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);

		$options = array();

		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			$by_id = array();

			foreach ( $terms as $term ) {
				if ( $term instanceof WP_Term ) {
					$by_id[ (int) $term->term_id ] = $term;
				}
			}

			foreach ( $by_id as $term_id => $term ) {
				$names  = array( $term->name );
				$parent = (int) $term->parent;
				$guard  = 0;

				// Walk up the tree (guarded against broken parent loops).
				while ( $parent && isset( $by_id[ $parent ] ) && $guard < 20 ) {
					array_unshift( $names, $by_id[ $parent ]->name );
					$parent = (int) $by_id[ $parent ]->parent;
					++$guard;
				}

				$options[ $term_id ] = implode( ' › ', $names );
			}

			natcasesort( $options );
		}

		$this->category_options = $options;

		return $options;
	}

	/**
	 * Render a single field control. Titles and descriptions live in the
	 * surrounding row (render_row), so controls render bare.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Current value.
	 */
	private function render_field( $field, $value ) {
		$name     = 'wpdevart_ceo[' . $field['id'] . ']';
		$field_id = 'wpdevart-ceo-field-' . $field['id'];

		switch ( $field['type'] ) {
			case 'checkbox':
				echo '<span class="wpdevart-ceo-a-toggle">';
				echo '<input type="checkbox" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="yes" ' . checked( 'yes', $value, false ) . ' />';
				echo '<span class="wpdevart-ceo-a-toggle__track" aria-hidden="true"></span>';
				echo '</span>';
				break;

			case 'text':
				echo '<input type="text" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" />';
				break;

			case 'textarea':
				// Saved through sanitize_textarea_field(), which HTML-escapes
				// everything after a lone "<": shown as typed, and saving it
				// again keeps the value (wpdevart_ceo_textarea_text()).
				echo '<textarea id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" rows="4">' . esc_textarea( wpdevart_ceo_textarea_text( $value ) ) . '</textarea>';
				break;

			case 'color':
				$defaults      = wpdevart_ceo_default_settings();
				$default_color = isset( $defaults[ $field['id'] ] ) ? (string) $defaults[ $field['id'] ] : '';

				echo '<input type="text" class="wpdevart-ceo-a-color" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" data-default-color="' . esc_attr( $default_color ) . '" />';
				break;

			case 'number':
				echo '<input type="number" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '"'
					. ( isset( $field['min'] ) ? ' min="' . esc_attr( $field['min'] ) . '"' : '' )
					. ( isset( $field['max'] ) ? ' max="' . esc_attr( $field['max'] ) . '"' : '' )
					. ' />';
				break;

			case 'select':
				$current = is_scalar( $value ) ? (string) $value : '';

				echo '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '">';

				foreach ( (array) ( isset( $field['options'] ) ? $field['options'] : array() ) as $option_value => $option_label ) {
					echo '<option value="' . esc_attr( $option_value ) . '" ' . selected( $current, (string) $option_value, false ) . '>' . esc_html( $option_label ) . '</option>';
				}

				echo '</select>';
				break;

			case 'multicheck':
				$value = array_map( 'strval', (array) $value );

				echo '<div class="wpdevart-ceo-a-multicheck" id="' . esc_attr( $field_id ) . '" role="group" aria-labelledby="' . esc_attr( $field_id . '-title' ) . '">';

				foreach ( (array) ( isset( $field['options'] ) ? $field['options'] : array() ) as $option_value => $option_label ) {
					echo '<label>';
					echo '<input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $option_value ) . '" ' . checked( in_array( (string) $option_value, $value, true ), true, false ) . ' /> ';
					echo '<span>' . esc_html( $option_label ) . '</span>';
					echo '</label>';
				}

				echo '</div>';
				break;

			case 'page':
				$dropdown = wp_dropdown_pages(
					array(
						'name'              => esc_attr( $name ),
						'id'                => esc_attr( $field_id ),
						'selected'          => absint( $value ),
						'show_option_none'  => esc_html__( '— Select a page —', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'option_none_value' => '0',
						'echo'              => 0,
					)
				);

				if ( '' === (string) $dropdown ) {
					echo '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '"><option value="0">' . esc_html__( '— Select a page —', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</option></select>';
					break;
				}

				echo wp_kses(
					$dropdown,
					array(
						'select' => array(
							'name'  => true,
							'id'    => true,
							'class' => true,
						),
						'option' => array(
							'value'    => true,
							'selected' => true,
							'class'    => true,
						),
					)
				);
				break;

			case 'product_cats':
				$selected = array_map( 'absint', array_filter( (array) $value, 'is_scalar' ) );

				// A hidden empty value keeps "nothing selected" distinguishable
				// from "field not posted" (a multiple select posts nothing when empty).
				echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="" />';
				echo '<select multiple="multiple" class="wc-enhanced-select wpdevart-ceo-a-cats" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '[]" data-placeholder="' . esc_attr__( 'Choose categories…', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '">';

				foreach ( $this->category_options() as $term_id => $label ) {
					echo '<option value="' . esc_attr( $term_id ) . '"' . ( in_array( (int) $term_id, $selected, true ) ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
				}

				echo '</select>';
				break;

			default:
				/**
				 * Fires for unknown field types — print the control here.
				 *
				 * Pairs with `wpdevart_ceo_sanitize_field_{$type}` for saving.
				 * The callback must escape everything it outputs.
				 *
				 * @param array  $field Field definition.
				 * @param mixed  $value Current value.
				 * @param string $name  Input name attribute to post under.
				 */
				do_action( "wpdevart_ceo_render_field_{$field['type']}", $field, $value, $name );
		}
	}
}
