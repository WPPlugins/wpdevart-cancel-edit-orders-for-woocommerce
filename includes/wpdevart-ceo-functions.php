<?php
/**
 * Core helper functions: settings storage and defaults, templates, assets,
 * icons, capabilities, flash notices and milestones.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin instance.
 *
 * @return WPDEVART_CEO
 */
function wpdevart_ceo() {
	return WPDEVART_CEO::instance();
}

/**
 * Whether the premium add-on is active.
 *
 * @return bool
 */
function wpdevart_ceo_is_premium_active() {
	return defined( 'WPDEVART_CEOP_VERSION' );
}

/**
 * The cancellation reasons the plugin starts with, one per line.
 *
 * @return string
 */
function wpdevart_ceo_default_reasons() {
	return implode(
		"\n",
		array(
			__( 'I ordered by mistake', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'I chose the wrong size, colour or quantity', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'I found it cheaper elsewhere', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Delivery would take too long', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'I no longer need it', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Other reason', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		)
	);
}

/**
 * Default settings.
 *
 * Translations are resolved at call time, so the stored option only ever
 * holds the merchant's overrides. Never call this before init.
 *
 * @return array
 */
function wpdevart_ceo_default_settings() {
	$defaults = array(
		// General › Status.
		'store_mode'        => 'preview',

		// General › Change window.
		'window'            => array(
			'value' => 60,
			'unit'  => 'minutes',
		),
		'cancel_same'       => 'yes',
		'cancel_window'     => array(
			'value' => 60,
			'unit'  => 'minutes',
		),
		'window_statuses'   => array( 'processing', 'on-hold' ),

		// General › Hold.
		'hold_orders'       => 'no',

		// Cancellation.
		'cancel_enabled'    => 'yes',
		'cancel_mode'       => 'request',
		'cancel_items'      => 'yes',
		'cancel_unpaid'     => 'yes',
		'reasons_mode'      => 'optional',
		'reasons'           => wpdevart_ceo_default_reasons(),
		'reason_comment'    => 'yes',

		// Cancellation › Pre-orders (shown when WpDevArt Pre-Orders is active).
		'preorder_cancel'     => 'request',
		'preorder_lock_items' => 'yes',

		// Changes.
		'edit_shipping'     => 'yes',
		'edit_billing'      => 'yes',
		'edit_variation'    => 'yes',
		'edit_quantity'     => 'yes',
		'edit_note'         => 'yes',
		'all_good'          => 'yes',
		'pay_hours'         => 24,

		// Products.
		'no_change_cats'    => array(),
		'no_cancel_cats'    => array(),

		// Display.
		'show_thankyou'     => 'yes',
		'show_account_list' => 'yes',
		'show_view_order'   => 'yes',
		'show_email_link'   => 'yes',
		'show_countdown'    => 'yes',
		'customer_notes'    => 'yes',

		// Messages.
		'label_change'      => __( 'Change order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'label_cancel'      => __( 'Cancel order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		/* translators: Keep {time_left} as it is: it becomes the time left, such as "47 min". */
		'msg_window'        => __( 'You can change or cancel this order for {time_left}.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_closed'        => __( 'This order can no longer be changed online. Please contact us if you need help.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_contact'       => __( 'Please contact us to make this change.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_request_sent'  => __( 'Thank you. We have received your request and will reply by email.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_cancelled'     => __( 'Your order has been cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_changed'       => __( 'Your order has been updated.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		/* translators: Keep {amount} as it is: it becomes the amount to pay, such as "$12.00". */
		'msg_pay'           => __( 'Please pay {amount} to complete your change. Until then your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		'msg_all_good'      => __( 'Thank you. Your order is confirmed and we will prepare it now.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),

		// Tools › Data.
		'uninstall_cleanup' => 'no',
	);

	/**
	 * Filter the default settings. Add-ons register their own keys here.
	 *
	 * @param array $defaults Default settings.
	 */
	return apply_filters( 'wpdevart_ceo_default_settings', $defaults );
}

/**
 * Get all settings merged over the defaults.
 *
 * @return array
 */
function wpdevart_ceo_get_settings() {
	// Memoized per request: the defaults are rebuilt (translated) on every
	// call otherwise.
	$cached = wpdevart_ceo_settings_cache();

	if ( null !== $cached ) {
		return $cached;
	}

	$saved = get_option( 'wpdevart_ceo_settings', array() );

	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	return wpdevart_ceo_settings_cache( wp_parse_args( $saved, wpdevart_ceo_default_settings() ) );
}

/**
 * Holder for the memoized settings (a static that can be reset from outside).
 *
 * @param array|null $value New value to store, or null to read.
 * @param bool       $reset Drop the stored value.
 * @return array|null
 */
function wpdevart_ceo_settings_cache( $value = null, $reset = false ) {
	static $cache = null;

	if ( $reset ) {
		$cache = null;

		return null;
	}

	if ( null !== $value ) {
		$cache = $value;
	}

	return $cache;
}

/**
 * Drop the memoized settings: after the option changed, when the locale
 * switches (emails render in the customer's locale and default texts are
 * translated at read time) and when code switches to another site.
 */
function wpdevart_ceo_flush_settings_cache() {
	wpdevart_ceo_settings_cache( null, true );
}
add_action( 'update_option_wpdevart_ceo_settings', 'wpdevart_ceo_flush_settings_cache' );
add_action( 'add_option_wpdevart_ceo_settings', 'wpdevart_ceo_flush_settings_cache' );
add_action( 'delete_option_wpdevart_ceo_settings', 'wpdevart_ceo_flush_settings_cache' );
add_action( 'change_locale', 'wpdevart_ceo_flush_settings_cache' );
add_action( 'switch_blog', 'wpdevart_ceo_flush_settings_cache' );

/**
 * Get one setting value.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Fallback when the key is unknown.
 * @return mixed
 */
function wpdevart_ceo_get_option( $key, $default = '' ) {
	$settings = wpdevart_ceo_get_settings();

	return isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
}

/**
 * Whether a yes/no setting is on.
 *
 * @param string $key Setting key.
 * @return bool
 */
function wpdevart_ceo_is_enabled( $key ) {
	return 'yes' === wpdevart_ceo_get_option( $key );
}

/**
 * A duration setting (value + unit) in seconds, at least 5 minutes and at
 * most 30 days.
 *
 * @param string $key Setting key.
 * @return int Seconds.
 */
function wpdevart_ceo_get_duration( $key ) {
	return wpdevart_ceo_duration_seconds( wpdevart_ceo_get_option( $key, array() ) );
}

/**
 * Seconds of a duration array( value, unit ).
 *
 * @param mixed $duration Duration array.
 * @return int Seconds, clamped to 5 minutes – 30 days.
 */
function wpdevart_ceo_duration_seconds( $duration ) {
	$units = array(
		'minutes' => MINUTE_IN_SECONDS,
		'hours'   => HOUR_IN_SECONDS,
		'days'    => DAY_IN_SECONDS,
	);
	$value = is_array( $duration ) && isset( $duration['value'] ) ? absint( $duration['value'] ) : 60;
	$unit  = is_array( $duration ) && isset( $duration['unit'], $units[ $duration['unit'] ] ) ? $duration['unit'] : 'minutes';

	return (int) min( 30 * DAY_IN_SECONDS, max( 5 * MINUTE_IN_SECONDS, $value * $units[ $unit ] ) );
}

/**
 * Store setting values from code (settings import), the way a save of the
 * settings screen stores them: sanitized by WPDEVART_CEO_Settings::sanitize_values()
 * (ids that are not registered fields are dropped) and merged into the
 * stored overrides, where a value equal to its default removes the override.
 *
 * @param array  $values  Setting id => raw value.
 * @param string $context What stores the values: import | go_live | an add-on's own key.
 * @return bool True when registered values were stored.
 */
function wpdevart_ceo_update_settings( array $values, $context = 'import' ) {
	if ( ! class_exists( 'WPDEVART_CEO_Settings' ) ) {
		return false;
	}

	$clean = WPDEVART_CEO_Settings::sanitize_values( $values );

	if ( ! $clean ) {
		return false;
	}

	$settings = get_option( 'wpdevart_ceo_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	$defaults = wpdevart_ceo_default_settings();

	foreach ( $clean as $id => $value ) {
		if ( isset( $defaults[ $id ] ) && is_scalar( $value ) && is_scalar( $defaults[ $id ] ) && (string) $value === (string) $defaults[ $id ] ) {
			unset( $settings[ $id ] );
		} elseif ( isset( $defaults[ $id ] ) && is_array( $value ) && is_array( $defaults[ $id ] ) && $value == $defaults[ $id ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- arrays from a form and from the defaults differ in key types only.
			unset( $settings[ $id ] );
		} else {
			$settings[ $id ] = $value;
		}
	}

	update_option( 'wpdevart_ceo_settings', $settings );
	wpdevart_ceo_flush_settings_cache();
	wpdevart_ceo_mark_milestone( 'settings_saved' );

	/** This action is documented in includes/admin/class-wpdevart-ceo-settings.php */
	do_action( 'wpdevart_ceo_settings_saved', is_scalar( $context ) ? (string) $context : 'import', $settings );

	return true;
}

/**
 * Whether customers see the Change and Cancel buttons: the store is live, or
 * it is in test mode and the current user may manage the store.
 *
 * @return bool
 */
function wpdevart_ceo_is_visible() {
	if ( 'live' === wpdevart_ceo_get_option( 'store_mode', 'preview' ) ) {
		$visible = true;
	} else {
		$visible = is_user_logged_in() && wpdevart_ceo_current_user_can( 'settings' );
	}

	/**
	 * Filter whether customers see the order actions on this request.
	 *
	 * @param bool $visible Whether the Change and Cancel buttons are shown.
	 */
	return (bool) apply_filters( 'wpdevart_ceo_is_visible', $visible );
}

/**
 * Whether the plugin is in test mode (only shop managers see the buttons).
 *
 * @return bool
 */
function wpdevart_ceo_is_preview() {
	return 'live' !== wpdevart_ceo_get_option( 'store_mode', 'preview' );
}

/**
 * Load a template, allowing theme overrides in
 * {theme}/wpdevart-cancel-edit-orders-for-woocommerce/{template}.
 *
 * Templates receive their data as the $args array (no extract()).
 *
 * @param string $template Relative template path, e.g. 'order-actions.php'.
 * @param array  $args     Template data.
 */
function wpdevart_ceo_get_template( $template, $args = array() ) {
	$template = ltrim( (string) $template, '/' );
	$args     = is_array( $args ) ? $args : array();
	$located  = locate_template( array( 'wpdevart-cancel-edit-orders-for-woocommerce/' . $template ) );
	$file     = $located ? $located : WPDEVART_CEO_PLUGIN_DIR . 'templates/' . $template;

	/**
	 * Filter the resolved template file path.
	 *
	 * @param string $file     Absolute path.
	 * @param string $template Relative template name.
	 * @param array  $args     Template data.
	 */
	$file = apply_filters( 'wpdevart_ceo_template_file', $file, $template, $args );

	if ( ! $file || ! is_string( $file ) || ! file_exists( $file ) ) {
		return;
	}

	include $file;
}

/**
 * Render a template into a string.
 *
 * @param string $template Relative template path.
 * @param array  $args     Template data.
 * @return string
 */
function wpdevart_ceo_get_template_html( $template, $args = array() ) {
	ob_start();

	try {
		wpdevart_ceo_get_template( $template, $args );
	} catch ( Throwable $error ) {
		ob_end_clean();

		throw $error;
	}

	return (string) ob_get_clean();
}

/**
 * Text for a plain-text email: tags stripped and HTML entities turned back
 * into characters. Plain text is not HTML, and WooCommerce's plain-text
 * clean-up drops entities it does not know, such as the &#039; that
 * esc_html() makes of an apostrophe ("can't" would read "cant").
 *
 * @param string $text Text.
 * @return string
 */
function wpdevart_ceo_plain_text( $text ) {
	return wp_specialchars_decode( wp_strip_all_tags( is_scalar( $text ) ? (string) $text : '' ), ENT_QUOTES );
}

/**
 * The text to show in a textarea for a value saved through
 * sanitize_textarea_field(). Escape the result with esc_textarea().
 *
 * @param string $stored Stored value.
 * @return string
 */
function wpdevart_ceo_textarea_text( $stored ) {
	$stored  = is_scalar( $stored ) ? (string) $stored : '';
	$decoded = wp_specialchars_decode( $stored, ENT_QUOTES );

	if ( $decoded === $stored ) {
		return $stored;
	}

	return sanitize_textarea_field( $decoded ) === $stored ? $decoded : $stored;
}

/**
 * Cache-busting asset version: the file's modification time.
 *
 * @param string $relative_path Path relative to the plugin directory.
 * @return string
 */
function wpdevart_ceo_asset_version( $relative_path ) {
	$file = WPDEVART_CEO_PLUGIN_DIR . ltrim( (string) $relative_path, '/' );

	return file_exists( $file ) ? (string) filemtime( $file ) : WPDEVART_CEO_VERSION;
}

/**
 * Inline SVG icons (admin header and storefront).
 *
 * @param string $name Icon name: edit, cancel, clock, check.
 * @return string SVG markup (escape with wp_kses( ..., wpdevart_ceo_kses_icon() )).
 */
function wpdevart_ceo_icon( $name ) {
	$open  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">';
	$icons = array(
		// Tabler Icons "edit", "circle-x", "clock" and "circle-check" (MIT License, https://tabler.io/icons).
		'edit'   => $open . '<path d="M7 7H6a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2-2v-1"/><path d="M20.385 6.585a2.1 2.1 0 0 0-2.97-2.97L9 12v3h3l8.385-8.415z"/><path d="M16 5l3 3"/></svg>',
		'cancel' => $open . '<circle cx="12" cy="12" r="9"/><path d="M10 10l4 4m0-4l-4 4"/></svg>',
		'clock'  => $open . '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 15"/></svg>',
		'check'  => $open . '<circle cx="12" cy="12" r="9"/><path d="M9 12l2 2l4-4"/></svg>',
	);

	/**
	 * Filter an icon's SVG markup.
	 *
	 * @param string $svg  SVG markup.
	 * @param string $name Icon name.
	 */
	return (string) apply_filters( 'wpdevart_ceo_icon', isset( $icons[ $name ] ) ? $icons[ $name ] : '', $name );
}

/**
 * wp_kses() allowlist for the inline SVG icons (attribute keys lowercase —
 * kses lowercases attributes before matching).
 *
 * @return array
 */
function wpdevart_ceo_kses_icon() {
	$allowed = array(
		'svg'      => array(
			'xmlns'           => true,
			'viewbox'         => true,
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'aria-hidden'     => true,
			'focusable'       => true,
			'class'           => true,
			'width'           => true,
			'height'          => true,
		),
		'circle'   => array(
			'cx' => true,
			'cy' => true,
			'r'  => true,
		),
		'path'     => array( 'd' => true ),
		'polyline' => array( 'points' => true ),
		'line'     => array(
			'x1' => true,
			'y1' => true,
			'x2' => true,
			'y2' => true,
		),
		'rect'     => array(
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
			'ry'     => true,
		),
	);

	/**
	 * Filter the SVG allowlist for icons.
	 *
	 * @param array $allowed kses allowlist.
	 */
	return (array) apply_filters( 'wpdevart_ceo_kses_icon', $allowed );
}

/**
 * wp_kses() allowlist for the merchant's messages: bold, italics, links and
 * line breaks only.
 *
 * @return array
 */
function wpdevart_ceo_kses_message() {
	return array(
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'br'     => array(),
		'a'      => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);
}

/**
 * Capability required for a plugin action (settings, orders, requests). Every
 * action needs manage_woocommerce (administrators and shop managers); the
 * filter lets add-ons map actions to finer-grained capabilities.
 *
 * @param string $action Action key.
 * @return string
 */
function wpdevart_ceo_capability( $action = 'settings' ) {
	/**
	 * Filter the capability required for a plugin action.
	 *
	 * @param string $capability Capability name.
	 * @param string $action     Action key.
	 */
	return (string) apply_filters( 'wpdevart_ceo_capability', 'manage_woocommerce', (string) $action );
}

/**
 * Whether the current user may perform a plugin action.
 *
 * @param string $action Action key, see wpdevart_ceo_capability().
 * @return bool
 */
function wpdevart_ceo_current_user_can( $action = 'settings' ) {
	return current_user_can( wpdevart_ceo_capability( $action ) );
}

/**
 * Queue an admin notice for the current user, shown on the next admin page
 * load (survives the redirect after an action).
 *
 * @param string $message   Plain-text message.
 * @param string $type      success|warning|error|info.
 * @param string $link_url  Optional link URL.
 * @param string $link_text Optional link text.
 */
function wpdevart_ceo_add_notice( $message, $type = 'success', $link_url = '', $link_text = '' ) {
	$user_id = get_current_user_id();

	if ( ! $user_id ) {
		return;
	}

	$key     = 'wpdevart_ceo_notices_' . $user_id;
	$notices = get_transient( $key );

	if ( ! is_array( $notices ) ) {
		$notices = array();
	}

	$notices[] = array(
		'message'   => (string) $message,
		'type'      => in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ? $type : 'info',
		'link_url'  => (string) $link_url,
		'link_text' => (string) $link_text,
	);

	set_transient( $key, $notices, 10 * MINUTE_IN_SECONDS );
}

/**
 * Take (and clear) the current user's queued notices.
 *
 * @return array
 */
function wpdevart_ceo_take_notices() {
	$user_id = get_current_user_id();

	if ( ! $user_id ) {
		return array();
	}

	$key     = 'wpdevart_ceo_notices_' . $user_id;
	$notices = get_transient( $key );

	if ( ! is_array( $notices ) || ! $notices ) {
		return array();
	}

	delete_transient( $key );

	return $notices;
}

/**
 * Recorded milestones: key => timestamp (settings_saved, cancel_reviewed,
 * went_live, first_change).
 *
 * @return array
 */
function wpdevart_ceo_get_milestones() {
	$milestones = get_option( 'wpdevart_ceo_milestones', array() );

	return is_array( $milestones ) ? $milestones : array();
}

/**
 * Record a milestone the first time it happens.
 *
 * @param string $key Milestone key.
 * @return bool True when it was recorded now for the first time.
 */
function wpdevart_ceo_mark_milestone( $key ) {
	$key = sanitize_key( (string) $key );

	if ( '' === $key ) {
		return false;
	}

	$milestones = wpdevart_ceo_get_milestones();

	if ( ! empty( $milestones[ $key ] ) ) {
		return false;
	}

	$milestones[ $key ] = time();

	update_option( 'wpdevart_ceo_milestones', $milestones, false );

	return true;
}
