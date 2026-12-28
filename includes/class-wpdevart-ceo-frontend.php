<?php
/**
 * Customer side: the Change and Cancel buttons, the "Change my order" page
 * (My Account endpoint for customers with an account, a signed link for
 * guests) and the form handling behind it.
 *
 * Every change is a POST with a nonce. Item changes and cancellations show a
 * preview (what changes, what is refunded, what is paid) and are applied on
 * confirmation; after applying, the page redirects (so a reload never repeats
 * a change).
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storefront component.
 */
class WPDEVART_CEO_Frontend {

	/**
	 * Preview to show on this request (set by the POST handler).
	 *
	 * @var array|null type (items|cancel), plan, input.
	 */
	private $preview = null;

	/**
	 * Orders whose box was already printed on this request (the hook, the
	 * block, the shortcode and the Elementor widget never print it twice).
	 *
	 * @var array<int, bool>
	 */
	private $printed = array();

	/**
	 * What the customer typed in a form whose change failed (shown again).
	 *
	 * @var array|null type (shipping|billing|note|cancel), values.
	 */
	private $posted = null;

	/**
	 * Notices of a guest-link request, taken before the page content renders
	 * (a page builder's My Account widget would print and clear them).
	 *
	 * @var array|null Notice type => notices.
	 */
	private $guest_notices = null;

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_assets' ), 5 );
		add_shortcode( 'wpdevart_ceo_order_actions', array( $this, 'shortcode' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 99 );
		add_filter( 'woocommerce_endpoint_' . WPDEVART_CEO_Links::ENDPOINT . '_title', array( $this, 'endpoint_title' ), 10, 2 );
		add_action( 'woocommerce_account_' . WPDEVART_CEO_Links::ENDPOINT . '_endpoint', array( $this, 'render_endpoint' ) );
		add_filter( 'the_content', array( $this, 'guest_placeholder' ), 1 );
		add_filter( 'the_content', array( $this, 'guest_content' ), 1000 );
		add_action( 'template_redirect', array( $this, 'no_cache' ), 5 );
		add_action( 'template_redirect', array( $this, 'guest_session' ), 6 );
		add_action( 'template_redirect', array( $this, 'handle_post' ), 20 );
		add_action( 'template_redirect', array( $this, 'stash_guest_notices' ), 99 );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'account_actions' ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'no_order_again' ), 5 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_box' ), 15 );
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou_verified' ), 5 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'email_link' ), 20, 4 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
	}

	/* Routing -------------------------------------------------------------- */

	/**
	 * Register the My Account endpoint with WooCommerce.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function add_query_var( $vars ) {
		$vars[ WPDEVART_CEO_Links::ENDPOINT ] = WPDEVART_CEO_Links::ENDPOINT;

		return $vars;
	}

	/**
	 * Flush rewrite rules once after activation or an update (the endpoint is
	 * new).
	 */
	public function maybe_flush_rewrite_rules() {
		if ( get_option( 'wpdevart_ceo_flush_rewrite' ) ) {
			delete_option( 'wpdevart_ceo_flush_rewrite' );
			flush_rewrite_rules();
		}
	}

	/**
	 * Title of the endpoint page.
	 *
	 * @param string $title    Title.
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	public function endpoint_title( $title, $endpoint = '' ) {
		global $wp;

		$id    = isset( $wp->query_vars[ WPDEVART_CEO_Links::ENDPOINT ] ) ? absint( $wp->query_vars[ WPDEVART_CEO_Links::ENDPOINT ] ) : 0;
		$order = $id ? WPDEVART_CEO_Order::get( $id ) : null;

		// The order number, as on the page and in the emails (order number
		// plugins), and only to the order's own customer.
		if ( ! $order || ! is_user_logged_in() || get_current_user_id() !== $order->get_customer_id() || WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return __( 'Change order', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		/* translators: %s: order number. */
		return sprintf( __( 'Change order #%s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() );
	}

	/**
	 * Whether this request shows the change page.
	 *
	 * @return bool
	 */
	private function is_change_page() {
		global $wp;

		return ( function_exists( 'is_account_page' ) && is_account_page() ) && ( isset( $wp->query_vars[ WPDEVART_CEO_Links::ENDPOINT ] ) || isset( $_GET[ WPDEVART_CEO_Links::QUERY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only.
	}

	/**
	 * The change page is per customer: never cached.
	 */
	public function no_cache() {
		if ( ! $this->is_change_page() ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read.
		}

		nocache_headers();
	}

	/**
	 * Guest link: the visitor gets a WooCommerce session before the page is
	 * sent, so the forms' nonce belongs to this browser (WooCommerce ties
	 * logged-out nonces of "woocommerce" actions to the session) and a form
	 * copied from another browser is refused.
	 */
	public function guest_session() {
		if ( is_user_logged_in() || ! isset( $_GET[ WPDEVART_CEO_Links::QUERY ] ) || ! $this->is_change_page() || ! function_exists( 'WC' ) || ! WC()->session ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only.
			return;
		}

		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		// Some data keeps WooCommerce from clearing the session as empty, which
		// would change the nonce between the page and its form.
		if ( null === WC()->session->get( 'wpdevart_ceo_verified' ) ) {
			WC()->session->set( 'wpdevart_ceo_verified', array() );
		}
	}

	/**
	 * The nonce action of an order's forms. It starts with "woocommerce", so
	 * for guests WooCommerce ties it to the session.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private static function nonce_action( $order_id ) {
		return 'woocommerce-wpdevart-ceo-' . absint( $order_id );
	}

	/**
	 * Resolve who may see which order on this request.
	 *
	 * @param int    $order_id Order id (endpoint or form).
	 * @param string $token    Guest token ('' for account orders).
	 * @return array|WP_Error order, guest (bool), token, verified (bool).
	 */
	private function resolve( $order_id, $token ) {
		$denied = new WP_Error( 'wpdevart_ceo_denied', __( 'This order could not be found.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

		if ( '' !== $token ) {
			$order = WPDEVART_CEO_Links::verify( $token );

			if ( is_wp_error( $order ) ) {
				return $order;
			}

			// Orders of a customer account open through My Account only.
			if ( WPDEVART_CEO_Links::is_account_order( $order ) && get_current_user_id() !== $order->get_customer_id() ) {
				return new WP_Error( 'wpdevart_ceo_login', __( 'Please log in to your account to change this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			}

			$result = array(
				'order'    => $order,
				'guest'    => ! WPDEVART_CEO_Links::is_account_order( $order ),
				'token'    => $token,
				'verified' => WPDEVART_CEO_Links::is_account_order( $order ) || WPDEVART_CEO_Links::guest_verified( $order ),
			);
		} else {
			$order = WPDEVART_CEO_Order::get( absint( $order_id ) );

			if ( ! $order || ! is_user_logged_in() || get_current_user_id() !== $order->get_customer_id() || WPDEVART_CEO_Order::is_difference_order( $order ) ) {
				return $denied;
			}

			$result = array(
				'order'    => $order,
				'guest'    => false,
				'token'    => '',
				'verified' => true,
			);
		}

		if ( ! wpdevart_ceo_is_visible() ) {
			return $denied;
		}

		return $result;
	}

	/**
	 * URL of the change page for a resolved request.
	 *
	 * @param array $access Resolved access.
	 * @return string
	 */
	private function page_url( array $access ) {
		if ( '' !== $access['token'] ) {
			return add_query_arg( WPDEVART_CEO_Links::QUERY, $access['token'], wc_get_page_permalink( 'myaccount' ) );
		}

		return WPDEVART_CEO_Links::url( $access['order'] );
	}

	/* Rendering ------------------------------------------------------------ */

	/**
	 * My Account › Change order.
	 *
	 * @param string $order_id Endpoint value.
	 */
	public function render_endpoint( $order_id ) {
		$access = $this->resolve( absint( $order_id ), '' );

		if ( is_wp_error( $access ) ) {
			wc_print_notice( $access->get_error_message(), 'error' );
			return;
		}

		$this->render_page( $access );
	}

	/**
	 * Whether this content filter call renders the My Account page for a
	 * guest link (classic themes render it in the loop, block themes through
	 * the post-content block).
	 *
	 * @return bool
	 */
	private function is_guest_content() {
		return isset( $_GET[ WPDEVART_CEO_Links::QUERY ] ) && function_exists( 'is_account_page' ) && is_account_page() && (int) get_the_ID() === (int) wc_get_page_id( 'myaccount' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
	}

	/**
	 * Guest link, before shortcodes run: the My Account shortcode (a login
	 * form for guests, which would also print and clear the notices) is
	 * replaced by a placeholder.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function guest_placeholder( $content ) {
		return $this->is_guest_content() ? '<!--wpdevart-ceo-guest-page-->' : $content;
	}

	/**
	 * Guest link: take the notices (the result of a form, a wrong email)
	 * before the page renders. Page builders render the My Account page
	 * themselves, and its login form prints and clears every notice before
	 * guest_content() replaces that output.
	 */
	public function stash_guest_notices() {
		if ( ! $this->is_guest_content() || ! function_exists( 'wc_get_notices' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$this->guest_notices = wc_get_notices();
		wc_clear_notices();
	}

	/**
	 * Guest link: the page content is the change page.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function guest_content( $content ) {
		static $html = null;

		if ( ! $this->is_guest_content() ) {
			return $content;
		}

		if ( null !== $html ) {
			return $html;
		}

		$token  = isset( $_GET[ WPDEVART_CEO_Links::QUERY ] ) ? sanitize_text_field( wp_unslash( $_GET[ WPDEVART_CEO_Links::QUERY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is signed.
		$access = $this->resolve( 0, $token );

		ob_start();
		echo '<div class="woocommerce wpdevart-ceo-guest">';

		// The notices taken before the page rendered, then any added since.
		if ( is_array( $this->guest_notices ) && $this->guest_notices ) {
			wc_set_notices( array_merge_recursive( $this->guest_notices, (array) wc_get_notices() ) );
		}

		$this->guest_notices = null;

		wc_print_notices();

		if ( is_wp_error( $access ) ) {
			wc_print_notice( $access->get_error_message(), 'error' );
		} else {
			$this->render_page( $access );
		}

		echo '</div>';

		$html = (string) ob_get_clean();

		return $html;
	}

	/**
	 * The change page.
	 *
	 * @param array $access Resolved access.
	 */
	private function render_page( array $access ) {
		$order = $access['order'];

		WPDEVART_CEO_Window::flush( $order->get_id() );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( null === $this->preview && 'POST' !== $method ) {
			/**
			 * The change page was opened (not a form sent): an add-on may show a
			 * preview with set_preview(), such as a product offered in an email.
			 * Read-only: nothing may change here, a link never acts by itself.
			 *
			 * @since API level 2.
			 *
			 * @param WPDEVART_CEO_Frontend $frontend This object.
			 * @param WC_Order              $order    Order.
			 * @param array                 $access   Resolved access (verified: whether the visitor confirmed it is theirs).
			 */
			do_action( 'wpdevart_ceo_page_opened', $this, $order, $access );
		}

		$state = WPDEVART_CEO_Window::state( $order );

		wpdevart_ceo_get_template(
			'change-order.php',
			array(
				'order'      => $order,
				'state'      => $state,
				'access'     => $access,
				'page_url'   => $this->page_url( $access ),
				'preview'    => $this->preview,
				'reasons'    => self::reasons(),
				'items'      => $this->item_rows( $order, $state ),
				'pay_links'  => self::pay_links( $order ),
				'test_mode'  => wpdevart_ceo_is_preview(),
				'time_left'  => WPDEVART_CEO_Window::seconds_left( $order ),
				'nonce_name' => 'wpdevart_ceo_nonce',
				'nonce'      => wp_create_nonce( self::nonce_action( $order->get_id() ) ),
				'posted'     => $this->posted,
			)
		);
	}

	/**
	 * The cancellation reasons of the settings.
	 *
	 * @return string[]
	 */
	public static function reasons() {
		$lines = preg_split( '/\r\n|\r|\n/', (string) wpdevart_ceo_get_option( 'reasons', '' ) );

		return array_values( array_filter( array_map( 'trim', (array) $lines ), 'strlen' ) );
	}

	/**
	 * Unpaid difference orders with their pay links: only those that can
	 * still be paid (in time, the order not shipped or cancelled; see
	 * WPDEVART_CEO_Money::payable_in_time()).
	 *
	 * @param WC_Order $order Order.
	 * @return array[] id (since API level 2), order_number, amount (text), url.
	 */
	public static function pay_links( WC_Order $order ) {
		$links = array();

		foreach ( WPDEVART_CEO_Order::unpaid_children( $order ) as $child ) {
			if ( ! $child->needs_payment() ) {
				continue;
			}

			$links[] = array(
				'id'           => (int) $child->get_id(),
				'order_number' => $child->get_order_number(),
				'amount'       => WPDEVART_CEO_Changes::money( $child, $child->get_total() ),
				'url'          => $child->get_checkout_payment_url(),
			);
		}

		return $links;
	}

	/**
	 * Rows of the items form: what each line allows and its options.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $state Window state.
	 * @return array[]
	 */
	private function item_rows( WC_Order $order, array $state ) {
		$rows = array();

		// Prices are in the visitor's currency: for an order paid in another
		// currency, amounts are converted into it when a rate is known (the
		// premium add-on); without one only options at the same price can be
		// chosen (as the change itself allows), and no amount is shown.
		$foreign = $order->get_currency() !== get_woocommerce_currency() && null === WPDEVART_CEO_Money::order_price( $order, 1.0 );

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$left = WPDEVART_CEO_Money::qty_left( $order, $item );

			if ( $left <= 0 ) {
				continue;
			}

			$rules   = isset( $state['items'][ $item_id ] ) ? $state['items'][ $item_id ] : array();
			$product = $item->get_product();
			$min     = ! empty( $rules['cancel_item'] ) ? 0 : ( ! empty( $rules['qty_down'] ) ? 1 : $left );
			$max     = $left;

			if ( ! empty( $rules['qty_up'] ) && $product ) {
				$stock = $product->managing_stock() && ! $product->backorders_allowed() ? (int) $product->get_stock_quantity() : 99;
				$cap   = $product->get_max_purchase_quantity();
				$max   = $left + max( 0, $stock );
				$max   = $cap > 0 ? min( $max, $cap ) : $max;
				$max   = min( $max, $left + 99 );
			}

			$options = array();

			if ( ! empty( $rules['swap'] ) && $product instanceof WC_Product_Variation ) {
				$parent = wc_get_product( $product->get_parent_id() );
				$base   = (float) wc_get_price_to_display( $product );

				if ( $parent instanceof WC_Product_Variable ) {
					foreach ( $parent->get_children() as $child_id ) {
						$variation = wc_get_product( $child_id );

						if ( ! $variation instanceof WC_Product_Variation || $variation->get_id() === $product->get_id() || ! $variation->is_purchasable() || ! $variation->variation_is_visible() || ! $variation->is_in_stock() || WPDEVART_CEO_Own_Plugins::is_preorder_product( $variation ) ) {
							continue;
						}

						$defined = true;

						foreach ( $variation->get_variation_attributes( false ) as $value ) {
							if ( '' === (string) $value ) {
								$defined = false;
							}
						}

						if ( ! $defined ) {
							continue;
						}

						if ( $foreign && abs( WPDEVART_CEO_Money::round( (float) wc_get_price_excluding_tax( $variation ) - (float) wc_get_price_excluding_tax( $product ) ) ) > 0 ) {
							continue;
						}

						$diff  = (float) wc_get_price_to_display( $variation ) - $base;
						$diff  = $order->get_currency() !== get_woocommerce_currency() ? (float) WPDEVART_CEO_Money::order_price( $order, $diff, $variation ) : $diff;
						$label = wc_get_formatted_variation( $variation, true, false, false );

						if ( ! $foreign && abs( $diff ) >= 0.005 ) {
							$label .= ' (' . ( $diff > 0 ? '+' : '−' ) . html_entity_decode( wp_strip_all_tags( wc_price( abs( $diff ), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) . ')';
						}

						$options[ $variation->get_id() ] = $label;
					}
				}
			}

			$rows[] = array(
				'id'       => $item_id,
				'name'     => $item->get_name(),
				'item'     => $item,
				'product'  => $product,
				'qty'      => $left,
				'min'      => $min,
				'max'      => $max,
				'options'  => $options,
				'current'  => $product instanceof WC_Product_Variation ? wc_get_formatted_variation( $product, true, false, false ) : '',
				'editable' => $min !== $max || $options,
				'locked'   => isset( $rules['locked'] ) ? $rules['locked'] : '',
			);
		}

		return $rows;
	}

	/* Messages ------------------------------------------------------------- */

	/**
	 * A message of the settings with its placeholders, as safe HTML.
	 *
	 * @param string   $key   Setting key.
	 * @param WC_Order $order Order.
	 * @param array    $extra Extra placeholders, e.g. array( '{amount}' => '$5.00' ).
	 * @param bool     $live  Wrap the time left in a span the script keeps up to date.
	 * @return string
	 */
	public static function message( $key, WC_Order $order, array $extra = array(), $live = false ) {
		$deadline = max( WPDEVART_CEO_Window::deadline( $order ), WPDEVART_CEO_Window::deadline( $order, 'cancel' ) );
		$left     = WPDEVART_CEO_Window::human_left( WPDEVART_CEO_Window::seconds_left( $order ) );
		$replace  = array_merge(
			array(
				'{time_left}'    => $live ? '[[wpdevart-ceo-left]]' : $left,
				'{deadline}'     => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $deadline ),
				'{order_number}' => $order->get_order_number(),
				'{amount}'       => '',
			),
			$extra
		);

		$raw = (string) wpdevart_ceo_get_option( $key );

		// A message that names the refund ({amount}) fits only when money was
		// refunded: otherwise the default text is shown, never "$0.00".
		if ( isset( $extra['{amount}'] ) && '' === $extra['{amount}'] && false !== strpos( $raw, '{amount}' ) ) {
			$defaults = wpdevart_ceo_default_settings();
			$raw      = isset( $defaults[ $key ] ) && false === strpos( (string) $defaults[ $key ], '{amount}' ) ? (string) $defaults[ $key ] : str_replace( '{amount}', '', $raw );
		}

		$text = wp_kses( strtr( $raw, array_map( 'esc_html', $replace ) ), wpdevart_ceo_kses_message() );

		return $live ? str_replace( '[[wpdevart-ceo-left]]', '<span class="wpdevart-ceo-left">' . esc_html( $left ) . '</span>', $text ) : $text;
	}

	/* Buttons ---------------------------------------------------------------- */

	/**
	 * Whether the order's customer sees the buttons right now.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null State when the buttons show.
	 */
	private function visible_state( WC_Order $order ) {
		if ( ! wpdevart_ceo_is_visible() || WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return null;
		}

		$state = WPDEVART_CEO_Window::state( $order );

		return $state['eligible'] ? $state : null;
	}

	/**
	 * Whether a state has anything the customer can do.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function can_act( array $state ) {
		return 'open' === $state['state'] && ( $state['can_cancel'] || $state['can_cancel_items'] || $state['can_edit_items'] || $state['can_edit_shipping'] || $state['can_edit_billing'] || $state['can_edit_note'] );
	}

	/**
	 * Whether a state lets the customer change something (items, an address or
	 * the note): the Change button. Cancelling the whole order has its own.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function can_change( array $state ) {
		return ! empty( $state['can_edit_items'] ) || ! empty( $state['can_cancel_items'] ) || ! empty( $state['can_edit_shipping'] ) || ! empty( $state['can_edit_billing'] ) || ! empty( $state['can_edit_note'] );
	}

	/**
	 * The Display switch for the page that shows an order's details: "My
	 * Account order page" on My Account, "Thank-you page" on the thank-you
	 * page and on any other page that prints the order details (custom
	 * thank-you pages).
	 *
	 * @return string Setting key.
	 */
	private static function page_switch() {
		$account = function_exists( 'is_account_page' ) && is_account_page() && ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() );

		return $account ? 'show_view_order' : 'show_thankyou';
	}

	/**
	 * The theme's button class for block themes (wp-element-button), as
	 * WooCommerce's own templates add it, with a leading space ('' otherwise).
	 *
	 * @return string
	 */
	public static function button_class() {
		$class = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		return '' !== $class ? ' ' . $class : '';
	}

	/**
	 * What the live time left does when it runs out: "closed" (nothing is
	 * left, the page says so), or "cancel" for an unpaid order that can still
	 * be cancelled while it waits for its payment (only the time line and the
	 * address and note forms go).
	 *
	 * @param array $state State.
	 * @return string closed|cancel
	 */
	public static function countdown_end( array $state ) {
		return ! empty( $state['waiting'] ) && ( ! empty( $state['can_cancel'] ) || ! empty( $state['can_cancel_items'] ) ) ? 'cancel' : 'closed';
	}

	/**
	 * My Account › Orders: a Change button and a Cancel button, for what the
	 * order allows (our Cancel replaces WooCommerce's, which cancels without a
	 * reason).
	 *
	 * @param array    $actions Actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function account_actions( $actions, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}

		// The same filter feeds the "Actions" row of the order details table
		// on the order and thank-you pages, where the plugin's own box shows the
		// buttons: each place follows its own Display switch.
		$list = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'orders' );

		if ( ! wpdevart_ceo_is_enabled( $list ? 'show_account_list' : self::page_switch() ) ) {
			return $actions;
		}

		$state = $this->visible_state( $order );

		if ( ! $state ) {
			return $actions;
		}

		$url = WPDEVART_CEO_Links::url( $order );

		if ( self::can_act( $state ) && $state['can_cancel'] ) {
			// WooCommerce's own Cancel (no reason, no refund) gives way to ours.
			unset( $actions['cancel'] );
		}

		if ( ! $list ) {
			return $actions;
		}

		if ( self::can_act( $state ) && self::can_change( $state ) ) {
			$actions['wpdevart-ceo-change'] = array(
				'url'        => $url,
				'name'       => (string) wpdevart_ceo_get_option( 'label_change' ),
				/* translators: %s: order number. */
				'aria-label' => sprintf( __( 'Change order %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() ),
			);
		}

		if ( self::can_act( $state ) && $state['can_cancel'] ) {
			$actions['wpdevart-ceo-cancel'] = array(
				'url'        => $url . '#wpdevart-ceo-cancel',
				'name'       => (string) wpdevart_ceo_get_option( 'label_cancel' ),
				/* translators: %s: order number. */
				'aria-label' => sprintf( __( 'Cancel order %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() ),
			);
		}

		foreach ( self::pay_links( $order ) as $link ) {
			$actions[ 'wpdevart-ceo-pay-' . sanitize_key( $link['order_number'] ) ] = array(
				'url'  => $link['url'],
				/* translators: %s: amount. */
				'name' => sprintf( __( 'Pay %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $link['amount'] ),
			);
		}

		return $actions;
	}

	/**
	 * The thank-you page marks a guest order as placed by this browser.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou_verified( $order_id ) {
		$order = WPDEVART_CEO_Order::get( $order_id );

		if ( $order && ! WPDEVART_CEO_Links::is_account_order( $order ) ) {
			WPDEVART_CEO_Links::mark_verified( $order );
		}
	}

	/**
	 * Under the order details (My Account order page, classic and block
	 * thank-you pages): time left, the buttons, a pending request or a
	 * difference to pay.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_box( $order ) {
		if ( ! $order instanceof WC_Order || $this->is_change_page() ) {
			return;
		}

		if ( ! WPDEVART_CEO_Order::is_difference_order( $order ) && ! wpdevart_ceo_is_enabled( self::page_switch() ) ) {
			return;
		}

		$html = $this->box_html( $order );

		if ( '' === $html ) {
			return;
		}

		// Pages other than My Account and the thank-you page print the order
		// details too (custom thank-you pages): the box brings its style and
		// script (printed in the footer when the head is already out).
		$this->enqueue_assets();

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by box_html() and its template.
	}

	/**
	 * A difference order is no purchase to repeat: no "Order again" button
	 * (WooCommerce prints it at priority 10 of the same hook).
	 *
	 * @param WC_Order $order Order.
	 */
	public function no_order_again( $order ) {
		if ( $order instanceof WC_Order && WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		}
	}

	/**
	 * The template data of an order's box, or null when there is nothing to
	 * show (changes closed, test mode, nothing to do).
	 *
	 * @param WC_Order $order Order (not a difference order).
	 * @return array|null
	 */
	private function box_args( WC_Order $order ) {
		$state = $this->visible_state( $order );

		if ( ! $state ) {
			return null;
		}

		$pay = self::pay_links( $order );

		if ( ! self::can_act( $state ) && 'request' !== $state['state'] && ! $pay ) {
			return null;
		}

		return array(
			'order'     => $order,
			'state'     => $state,
			'url'       => WPDEVART_CEO_Links::url( $order ),
			'can_act'   => self::can_act( $state ),
			'pay_links' => $pay,
			'time_left' => WPDEVART_CEO_Window::seconds_left( $order ),
		);
	}

	/**
	 * The box of an order: time left, the buttons, a pending request or a
	 * difference to pay; for a difference order, the order it pays for.
	 * Printed once per order and request.
	 *
	 * @param WC_Order $order Order.
	 * @return string Safe HTML ('' when there is nothing to show).
	 */
	private function box_html( WC_Order $order ) {
		$id = (int) $order->get_id();

		if ( isset( $this->printed[ $id ] ) ) {
			return '';
		}

		if ( WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			$parent = WPDEVART_CEO_Money::parent_of( $order );

			if ( ! $parent ) {
				return '';
			}

			$link = is_user_logged_in() && get_current_user_id() === $parent->get_customer_id()
				? '<a href="' . esc_url( $parent->get_view_order_url() ) . '">#' . esc_html( $parent->get_order_number() ) . '</a>'
				: '#' . esc_html( $parent->get_order_number() );

			// A dearer option is paid with a price-difference line only:
			// nothing of its own ships.
			$html = '<p class="wpdevart-ceo-box wpdevart-ceo-box--child">' . sprintf(
				$order->get_items( 'line_item' )
					/* translators: %s: linked order number. */
					? esc_html__( 'This order pays for the change you made to order %s. Its items ship together with that order.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
					/* translators: %s: linked order number. */
					: esc_html__( 'This order pays the price difference for the option you chose on order %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				$link
			) . '</p>';
		} else {
			$args = $this->box_args( $order );

			if ( ! $args ) {
				return '';
			}

			$html = (string) wpdevart_ceo_get_template_html( 'order-actions.php', $args );
		}

		$this->printed[ $id ] = true;

		return $html;
	}

	/* Block, shortcode and Elementor widget ---------------------------------- */

	/**
	 * Shortcode [wpdevart_ceo_order_actions order_id="123"]: the box of the
	 * order on this page, or of the customer's latest order that can still be
	 * changed when the id is left out.
	 *
	 * @param array|string $atts Attributes: order_id.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'order_id' => 0,
				'id'       => 0,
			),
			$atts,
			'wpdevart_ceo_order_actions'
		);

		return $this->render_actions( absint( $atts['order_id'] ) ? absint( $atts['order_id'] ) : absint( $atts['id'] ) );
	}

	/**
	 * The box for the block, the shortcode and the Elementor widget. Only the
	 * order's customer sees it.
	 *
	 * @param int $order_id Order id; 0 = the order of this page, else the
	 *                      signed-in customer's latest order that can still
	 *                      be changed.
	 * @return string Safe HTML ('' when there is nothing to show).
	 */
	public function render_actions( $order_id = 0 ) {
		if ( $this->is_change_page() ) {
			return '';
		}

		$order = $this->placed_order( absint( $order_id ) );

		if ( ! $order ) {
			return '';
		}

		$html = $this->box_html( $order );

		if ( '' !== $html ) {
			$this->enqueue_assets();
		}

		return $html;
	}

	/**
	 * The order a placed box shows, when the visitor may see it.
	 *
	 * @param int $order_id Order id (0 = from the page).
	 * @return WC_Order|null
	 */
	private function placed_order( $order_id ) {
		global $wp;

		// The order key in the URL proves the visitor placed the order, as on
		// WooCommerce's own thank-you page (custom thank-you pages pass it too).
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; compared with hash_equals().

		if ( ! $order_id && ! empty( $wp->query_vars['order-received'] ) ) {
			$order_id = absint( $wp->query_vars['order-received'] );
		}

		if ( ! $order_id && ! empty( $wp->query_vars['view-order'] ) ) {
			$order_id = absint( $wp->query_vars['view-order'] );
		}

		if ( ! $order_id && '' !== $key ) {
			$order_id = absint( wc_get_order_id_by_order_key( $key ) );
		}

		/**
		 * Filter the order shown by the "Change or cancel order" block,
		 * shortcode and Elementor widget, for example on a custom thank-you
		 * page that passes the order another way. The visitor must still be
		 * the order's customer, or the URL must hold the order key.
		 *
		 * @param int $order_id Order id; 0 = the signed-in customer's latest
		 *                      order that can still be changed.
		 */
		$order_id = absint( apply_filters( 'wpdevart_ceo_actions_order_id', $order_id ) );

		if ( ! $order_id ) {
			return $this->latest_order();
		}

		$order = WPDEVART_CEO_Order::get( $order_id );

		return $order && $this->may_view( $order, $key ) ? $order : null;
	}

	/**
	 * Whether the visitor may see an order's box: the signed-in customer of an
	 * account order; for a guest order, a browser that already confirmed the
	 * order, or the order key in the URL shortly after the order was placed
	 * or together with the browser's own checkout email (both as on
	 * WooCommerce's own thank-you page). Later the key alone is not enough:
	 * such URLs end up in browser histories and shared links.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Order key from the URL ('' if none).
	 * @return bool
	 */
	private function may_view( WC_Order $order, $key ) {
		$key_ok = '' !== $key && hash_equals( (string) $order->get_order_key(), $key );

		if ( WPDEVART_CEO_Links::is_account_order( $order ) ) {
			return is_user_logged_in() ? get_current_user_id() === $order->get_customer_id() : $key_ok;
		}

		if ( WPDEVART_CEO_Links::guest_verified( $order ) ) {
			return true;
		}

		if ( ! $key_ok ) {
			return false;
		}

		// The browser that placed the order: WooCommerce keeps the checkout
		// email in its session (custom thank-you pages may never run
		// WooCommerce's thank-you hook, which marks the browser).
		$session  = function_exists( 'WC' ) ? WC()->session : null;
		$customer = $session ? $session->get( 'customer' ) : null;
		$email    = is_array( $customer ) && isset( $customer['email'] ) ? (string) $customer['email'] : '';

		if ( '' !== $email && 0 === strcasecmp( $email, (string) $order->get_billing_email() ) ) {
			return true;
		}

		/** This filter is documented in woocommerce/src/Internal/Utilities/Users.php */
		$grace   = (int) apply_filters( 'woocommerce_order_email_verification_grace_period', 10 * MINUTE_IN_SECONDS, $order, 'order-received' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read the way WooCommerce reads it.
		$created = $order->get_date_created();

		if ( ! $created || time() - $created->getTimestamp() > $grace ) {
			return false;
		}

		// Shown right after the order: this browser keeps the box later too.
		WPDEVART_CEO_Links::mark_verified( $order );

		return true;
	}

	/**
	 * The signed-in customer's latest order (of the last five) that can still
	 * be changed, has a request waiting or a difference to pay.
	 *
	 * @return WC_Order|null
	 */
	private function latest_order() {
		if ( ! is_user_logged_in() ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'customer_id' => get_current_user_id(),
				'type'        => 'shop_order',
				'limit'       => 5,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		foreach ( (array) $orders as $order ) {
			if ( $order instanceof WC_Order && ! WPDEVART_CEO_Order::is_difference_order( $order ) && $this->box_args( $order ) ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * A "change or cancel" link in the customer's order emails while changes
	 * are open.
	 *
	 * @param WC_Order      $order         Order.
	 * @param bool          $sent_to_admin Whether the email goes to the store.
	 * @param bool          $plain_text    Plain-text email.
	 * @param WC_Email|null $email         Email.
	 */
	public function email_link( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! $order->get_id() || ! wpdevart_ceo_is_enabled( 'show_email_link' ) ) {
			return;
		}

		// WooCommerce's order confirmations, and WpDevArt Pre-Orders' one,
		// which pre-orders get instead of "Processing order".
		if ( ! $email instanceof WC_Email || ! in_array( $email->id, array( 'customer_processing_order', 'customer_on_hold_order', 'customer_invoice', 'wda_po_customer_pre_ordered' ), true ) ) {
			return;
		}

		// In test mode only shop managers' orders get the link.
		if ( wpdevart_ceo_is_preview() && ! ( $order->get_customer_id() && user_can( $order->get_customer_id(), wpdevart_ceo_capability( 'settings' ) ) ) ) {
			return;
		}

		if ( WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return;
		}

		WPDEVART_CEO_Window::flush( $order->get_id() );
		$state = WPDEVART_CEO_Window::state( $order );

		if ( ! self::can_act( $state ) ) {
			return;
		}

		$url  = WPDEVART_CEO_Links::is_account_order( $order ) ? WPDEVART_CEO_Links::url( $order ) : WPDEVART_CEO_Links::guest_url( $order );
		$text = self::message( 'msg_window', $order );

		// The link names what the order allows, like the buttons of the order
		// box; a link for cancelling only opens that section.
		$labels = array();

		if ( self::can_change( $state ) ) {
			$labels[] = (string) wpdevart_ceo_get_option( 'label_change' );
		} else {
			$url .= '#wpdevart-ceo-cancel';
		}

		if ( $state['can_cancel'] ) {
			$labels[] = (string) wpdevart_ceo_get_option( 'label_cancel' );
		}

		$label = implode( ' / ', $labels );

		if ( $plain_text ) {
			// Plain text is not HTML: an escaped apostrophe (&#039;) would be
			// dropped by WooCommerce's plain-text clean-up.
			$plain = static function ( $value ) {
				return wp_specialchars_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES );
			};

			echo "\n" . $plain( $text ) . "\n" . $plain( $label ) . ': ' . esc_url_raw( $url ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email: tags stripped, nothing is HTML.
			return;
		}

		echo '<div class="wpdevart-ceo-email" style="margin:0 0 24px;padding:12px 16px;border:1px solid #e5e5e5;border-radius:4px;">';
		echo '<p style="margin:0 0 8px;">' . wp_kses( $text, wpdevart_ceo_kses_message() ) . '</p>';
		echo '<p style="margin:0;"><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		echo '</div>';
	}

	/* Form handling ---------------------------------------------------------- */

	/**
	 * Handle a POST from the change page.
	 */
	public function handle_post() {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) || empty( $_POST['wpdevart_ceo_action'] ) || ! $this->is_change_page() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing; the nonce is checked below.
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified right below.
		$action   = sanitize_key( wp_unslash( $_POST['wpdevart_ceo_action'] ) );
		$order_id = isset( $_POST['wpdevart_ceo_order'] ) ? absint( $_POST['wpdevart_ceo_order'] ) : 0;
		$token    = isset( $_POST['wpdevart_ceo_token'] ) ? sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_token'] ) ) : '';
		$nonce    = isset( $_POST['wpdevart_ceo_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $order_id ) ) ) {
			wc_add_notice( __( 'This page has expired. Please try again.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'error' );
			return;
		}

		$access = $this->resolve( $order_id, $token );

		// The page that renders next resolves the same order and prints this
		// error itself (an expired link, test mode): no second copy here.
		if ( is_wp_error( $access ) ) {
			return;
		}

		if ( (int) $access['order']->get_id() !== $order_id ) {
			wc_add_notice( __( 'This order could not be found.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'error' );
			return;
		}

		$order = $access['order'];

		if ( 'verify_email' === $action ) {
			$this->verify_email( $access );
			return;
		}

		if ( ! $access['verified'] ) {
			return;
		}

		$result = $this->dispatch( $action, $order );

		if ( null === $result ) {
			return; // A preview: the page renders it.
		}

		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			return;
		}

		$this->result_notice( $action, $order, $result );

		wp_safe_redirect( $this->page_url( $access ) );
		exit;
	}

	/**
	 * Run one action.
	 *
	 * @param string   $action Action.
	 * @param WC_Order $order  Order.
	 * @return array|WP_Error|null Null for previews.
	 */
	private function dispatch( $action, WC_Order $order ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle_post() verified the nonce.
		switch ( $action ) {
			case 'cancel_preview':
				$this->preview = array(
					'type'  => 'cancel',
					'plan'  => WPDEVART_CEO_Changes::plan_cancel( $order ),
					'input' => array(
						'reason'  => isset( $_POST['wpdevart_ceo_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_reason'] ) ) : '',
						'comment' => isset( $_POST['wpdevart_ceo_comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wpdevart_ceo_comment'] ) ) : '',
					),
				);

				if ( 'required' === wpdevart_ceo_get_option( 'reasons_mode' ) && '' === $this->preview['input']['reason'] ) {
					$this->posted  = array(
						'type'   => 'cancel',
						'values' => $this->preview['input'],
					);
					$this->preview = null;
					wc_add_notice( __( 'Please choose a reason.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'error' );
				}

				return null;

			case 'cancel_confirm':
				$reason = isset( $_POST['wpdevart_ceo_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_reason'] ) ) : '';

				if ( '' !== $reason && ! in_array( $reason, self::reasons(), true ) ) {
					$reason = '';
				}

				$comment = wpdevart_ceo_is_enabled( 'reason_comment' ) && isset( $_POST['wpdevart_ceo_comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wpdevart_ceo_comment'] ) ) : '';

				// Shown again in the cancel form when the cancellation fails.
				$this->posted = array(
					'type'   => 'cancel',
					'values' => array(
						'reason'  => $reason,
						'comment' => $comment,
					),
				);

				/**
				 * Filter the arguments of a customer's cancellation (the form's
				 * nonce is verified; add-ons read their own posted fields).
				 *
				 * @since API level 2.
				 *
				 * @param array    $args  reason, comment, actor.
				 * @param WC_Order $order Order.
				 */
				$cancel_args = (array) apply_filters(
					'wpdevart_ceo_cancel_args',
					array(
						'reason'  => 'off' === wpdevart_ceo_get_option( 'reasons_mode' ) ? '' : $reason,
						'comment' => $comment,
						'actor'   => 'customer',
					),
					$order
				);

				$cancel_args['actor'] = 'customer';

				// The refund the confirmation showed: another amount is refused.
				$cancel_args['expect_refund'] = isset( $_POST['wpdevart_ceo_expect_refund'] ) ? (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_expect_refund'] ) ) ) : null;

				return WPDEVART_CEO_Changes::cancel( $order, $cancel_args );

			case 'items_preview':
				$changes = self::posted_items();
				$plan    = WPDEVART_CEO_Changes::plan_items( $order, $changes );

				if ( is_wp_error( $plan ) ) {
					wc_add_notice( $plan->get_error_message(), 'error' );
				} else {
					$this->preview = array(
						'type'  => 'items',
						'plan'  => $plan,
						'input' => $changes,
					);
				}

				return null;

			case 'items_confirm':
				return WPDEVART_CEO_Changes::apply_items(
					$order,
					self::posted_items(),
					array(
						'actor'         => 'customer',
						'expect_refund' => isset( $_POST['wpdevart_ceo_expect_refund'] ) ? (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_expect_refund'] ) ) ) : null,
						'expect_charge' => isset( $_POST['wpdevart_ceo_expect_charge'] ) ? (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['wpdevart_ceo_expect_charge'] ) ) ) : null,
					)
				);

			case 'shipping':
			case 'billing':
				$fields = array();

				foreach ( WPDEVART_CEO_Changes::address_keys( $action ) as $key ) {
					$name = $action . '_' . $key;

					if ( isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ) {
						$fields[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
					}
				}

				// When the address is refused (a postcode typo, a required field),
				// the form opens again with what the customer typed.
				$this->posted = array(
					'type'   => $action,
					'values' => $fields,
				);

				/**
				 * Show a confirmation before an address change is made (the
				 * premium add-on shows the new shipping and tax): return a
				 * preview array (see set_preview()), a WP_Error, or null to
				 * change the address now.
				 *
				 * @since API level 2.
				 *
				 * @param array|WP_Error|null $preview Null.
				 * @param WC_Order            $order   Order.
				 * @param string              $type    shipping|billing.
				 * @param array               $fields  Posted fields.
				 */
				$preview = apply_filters( 'wpdevart_ceo_address_preview', null, $order, $action, $fields );

				if ( is_wp_error( $preview ) ) {
					return $preview;
				}

				if ( is_array( $preview ) ) {
					$this->preview = $preview;

					return null;
				}

				return WPDEVART_CEO_Changes::change_address( $order, $action, $fields );

			case 'note':
				$note         = isset( $_POST['wpdevart_ceo_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wpdevart_ceo_note'] ) ) : '';
				$this->posted = array(
					'type'   => 'note',
					'values' => array( 'note' => $note ),
				);

				return WPDEVART_CEO_Changes::change_note( $order, $note );

			case 'all_good':
				return WPDEVART_CEO_Changes::all_good( $order );

			case 'withdraw':
				return WPDEVART_CEO_Changes::close_request( $order, '', 'customer' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		/**
		 * Run an add-on's own action of the change page (the form's nonce and
		 * the visitor's access are verified). Return a result array (a notice
		 * follows and the page reloads), a WP_Error (shown), or null after
		 * WPDEVART_CEO_Frontend::set_preview() (the page shows the preview).
		 *
		 * @since API level 2.
		 *
		 * @param array|WP_Error|null   $result   Unknown action error.
		 * @param string                $action   Posted action.
		 * @param WC_Order              $order    Order.
		 * @param WPDEVART_CEO_Frontend $frontend This object.
		 */
		return apply_filters( 'wpdevart_ceo_dispatch', new WP_Error( 'wpdevart_ceo_action', __( 'Unknown action.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ), $action, $order, $this );
	}

	/**
	 * Show a preview on the change page (an add-on's own confirmation step,
	 * printed by its wpdevart_ceo_render_preview action).
	 *
	 * @since API level 2.
	 *
	 * @param array $preview type (the add-on's own, never "items" or "cancel") and the add-on's data.
	 */
	public function set_preview( array $preview ) {
		$this->preview = $preview;
	}

	/**
	 * The posted item changes.
	 *
	 * @return array Item id => array( qty, variation_id ).
	 */
	private static function posted_items() {
		$changes = array();
		$posted  = isset( $_POST['wpdevart_ceo_items'] ) && is_array( $_POST['wpdevart_ceo_items'] ) ? wp_unslash( $_POST['wpdevart_ceo_items'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by handle_post(); each value is cast below.

		foreach ( $posted as $item_id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$changes[ absint( $item_id ) ] = array(
				'qty'          => isset( $row['qty'] ) && is_numeric( $row['qty'] ) ? absint( $row['qty'] ) : null,
				'variation_id' => isset( $row['variation_id'] ) ? absint( $row['variation_id'] ) : 0,
			);

			if ( null === $changes[ absint( $item_id ) ]['qty'] ) {
				unset( $changes[ absint( $item_id ) ]['qty'] );
			}
		}

		return $changes;
	}

	/**
	 * Guest email check: the visitor types the order's email address.
	 *
	 * @param array $access Resolved access.
	 */
	private function verify_email( array $access ) {
		$order    = $access['order'];
		$attempts = 'wpdevart_ceo_tries_' . $order->get_id();
		$tries    = (int) get_transient( $attempts );

		if ( $tries >= 5 ) {
			wc_add_notice( __( 'Too many attempts. Please try again in 15 minutes.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'error' );
			return;
		}

		$email = isset( $_POST['wpdevart_ceo_email'] ) ? sanitize_email( wp_unslash( $_POST['wpdevart_ceo_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_post() verified the nonce.

		if ( '' !== $email && hash_equals( strtolower( (string) $order->get_billing_email() ), strtolower( $email ) ) ) {
			delete_transient( $attempts );
			WPDEVART_CEO_Links::mark_verified( $order );
			wp_safe_redirect( $this->page_url( $access ) );
			exit;
		}

		set_transient( $attempts, $tries + 1, 15 * MINUTE_IN_SECONDS );
		wc_add_notice( __( 'That email address does not match the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'error' );
	}

	/**
	 * The notice after a change.
	 *
	 * @param string   $action Action.
	 * @param WC_Order $order  Order.
	 * @param array    $result Result.
	 */
	private function result_notice( $action, WC_Order $order, array $result ) {
		$order = WPDEVART_CEO_Order::get( $order->get_id() );
		$done  = isset( $result['done'] ) ? $result['done'] : '';

		if ( 'requested' === $done ) {
			wc_add_notice( self::message( 'msg_request_sent', $order ), 'success' );
			return;
		}

		if ( 'withdrawn' === $done ) {
			wc_add_notice( __( 'Your request was withdrawn. Your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'success' );
			return;
		}

		if ( 'cancelled' === $done ) {
			$text = self::message( 'msg_cancelled', $order, self::refund_placeholder( $order, $result ) );

			// The store's message names the amount itself ({amount}).
			if ( ! empty( $result['refund'] ) && ! self::has_amount( 'msg_cancelled' ) ) {
				$amount = WPDEVART_CEO_Changes::money( $order, $result['refund'] );
				$text  .= ' ' . ( ! empty( $result['manual'] )
					/* translators: %s: amount. */
					? sprintf( esc_html__( 'We will refund %s to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) )
					/* translators: %s: amount. */
					: sprintf( esc_html__( '%s has been refunded to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) ) );
			}

			/**
			 * Filter the notice after a customer cancelled an order (HTML,
			 * already escaped; escape what you add).
			 *
			 * @since API level 2.
			 *
			 * @param string   $text   Notice.
			 * @param WC_Order $order  Order.
			 * @param array    $result Cancel result (refund, manual, credit...).
			 */
			wc_add_notice( (string) apply_filters( 'wpdevart_ceo_cancelled_notice', $text, $order, $result ), 'success' );
			return;
		}

		if ( 'closed' === $done ) {
			wc_add_notice( self::message( 'msg_all_good', $order ), 'success' );
			return;
		}

		if ( 'items_confirm' === $action ) {
			$child = ! empty( $result['child'] ) && $result['child'] instanceof WC_Order;

			// Nothing changed yet (more units, a dearer option): the whole change
			// waits for the difference, whose pay box shows on the page.
			if ( $child && isset( $result['now'] ) && ! $result['now'] ) {
				wc_add_notice( esc_html__( 'Almost done: your change is made once you pay the difference.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'notice' );
				return;
			}

			$text = self::message( 'msg_changed', $order, self::refund_placeholder( $order, $result ) );

			if ( ! empty( $result['refund'] ) && ! self::has_amount( 'msg_changed' ) ) {
				$amount = WPDEVART_CEO_Changes::money( $order, $result['refund'] );
				$text  .= ' ' . ( ! empty( $result['manual'] )
					/* translators: %s: amount. */
					? sprintf( esc_html__( 'We will refund %s to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) )
					/* translators: %s: amount. */
					: sprintf( esc_html__( '%s has been refunded to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) ) );
			}

			// A mixed change: the rest waits for the difference (its pay box
			// shows on the page).
			if ( $child ) {
				$text .= ' ' . esc_html__( 'The changes that cost more are made once the difference is paid.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			}

			wc_add_notice( $text, 'success' );

			return;
		}

		// A change that waits for its difference (an add-on's address change
		// with dearer shipping, for example): its pay box shows on the page.
		if ( 'pending' === $done ) {
			wc_add_notice( esc_html__( 'Almost done: your change is made once you pay the difference.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), 'notice' );
			return;
		}

		$text = self::message( 'msg_changed', $order, self::refund_placeholder( $order, $result ) );

		if ( ! empty( $result['refund'] ) && ! self::has_amount( 'msg_changed' ) ) {
			$amount = WPDEVART_CEO_Changes::money( $order, (float) $result['refund'] );
			$text  .= ' ' . ( ! empty( $result['manual'] )
				/* translators: %s: amount. */
				? sprintf( esc_html__( 'We will refund %s to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) )
				/* translators: %s: amount. */
				: sprintf( esc_html__( '%s has been refunded to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $amount ) ) );
		}

		/**
		 * Filter the notice after an address, note or add-on change (HTML,
		 * already escaped; escape what you add).
		 *
		 * @since API level 2.
		 *
		 * @param string   $text   Notice.
		 * @param string   $action Posted action.
		 * @param WC_Order $order  Order.
		 * @param array    $result Result of the change.
		 */
		wc_add_notice( (string) apply_filters( 'wpdevart_ceo_changed_notice', $text, $action, $order, $result ), 'success' );
	}

	/**
	 * {amount} in the "Order cancelled" and "Order changed" messages: the
	 * amount refunded (or to be refunded by hand). Empty when nothing was
	 * refunded: message() then shows the default text instead.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $result Result of the change.
	 * @return array Placeholder => text.
	 */
	private static function refund_placeholder( WC_Order $order, array $result ) {
		$refund = isset( $result['refund'] ) ? (float) $result['refund'] : 0.0;

		return array( '{amount}' => $refund > 0 ? WPDEVART_CEO_Changes::money( $order, $refund ) : '' );
	}

	/**
	 * Whether the store's message names the amount itself.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	private static function has_amount( $key ) {
		return false !== strpos( (string) wpdevart_ceo_get_option( $key ), '{amount}' );
	}

	/* Assets ----------------------------------------------------------------- */

	/**
	 * Register the storefront style and script (the block, the shortcode and
	 * the Elementor widget load them wherever they are placed).
	 */
	public function register_assets() {
		wp_register_style( 'wpdevart-ceo-frontend', WPDEVART_CEO_PLUGIN_URL . 'assets/css/wpdevart-ceo-frontend.css', array(), wpdevart_ceo_asset_version( 'assets/css/wpdevart-ceo-frontend.css' ) );
		wp_register_script( 'wpdevart-ceo-frontend', WPDEVART_CEO_PLUGIN_URL . 'assets/js/wpdevart-ceo-frontend.js', array(), wpdevart_ceo_asset_version( 'assets/js/wpdevart-ceo-frontend.js' ), true );
	}

	/**
	 * Styles and the small script (time left, state fields) on order pages.
	 */
	public function assets() {
		if ( ! function_exists( 'is_account_page' ) || ( ! is_account_page() && ! is_order_received_page() ) ) {
			return;
		}

		$this->enqueue_assets();

		if ( $this->is_change_page() ) {
			wp_enqueue_script( 'wc-country-select' );
			wp_enqueue_script( 'wc-address-i18n' );
		}
	}

	/**
	 * Enqueue the storefront style and script with the script's texts (once).
	 */
	public function enqueue_assets() {
		static $localized = false;

		if ( ! wp_style_is( 'wpdevart-ceo-frontend', 'registered' ) ) {
			$this->register_assets();
		}

		wp_enqueue_style( 'wpdevart-ceo-frontend' );
		wp_enqueue_script( 'wpdevart-ceo-frontend' );

		if ( $localized ) {
			return;
		}

		$localized = true;

		// "N days" in the right plural form for every count the time left can
		// have (languages with more than two forms), as the page text has it.
		$days = array();

		for ( $count = 1; $count <= 31; $count++ ) {
			/* translators: 1: number of days, 2: number of hours. */
			$days[ $count ] = _n( '%1$s day %2$s h', '%1$s days %2$s h', $count, 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		wp_localize_script(
			'wpdevart-ceo-frontend',
			'wpdevartCeo',
			array(
				'day_forms'   => $days,
				/* translators: 1: number of hours, 2: number of minutes. */
				'hours'       => __( '%1$s h %2$s min', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				/* translators: %s: number of hours. */
				'whole_hours' => __( '%s h', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				/* translators: %s: number of minutes. */
				'minutes'     => __( '%s min', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'closed'      => wp_strip_all_tags( (string) wpdevart_ceo_get_option( 'msg_closed' ) ),
			)
		);
	}
}
