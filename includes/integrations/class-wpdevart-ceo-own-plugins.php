<?php
/**
 * Links to the developer's other WooCommerce plugins, through their existing
 * functions, hooks and order data only (they are never changed):
 *
 * - WpDevArt Estimated Delivery Date: the delivery estimate of an order is
 *   worked out again after its address or items change, and stays shown in
 *   the plugin's statuses.
 * - WpDevArt Pre-Orders: paid pre-orders ("Pre-Ordered") get the normal time
 *   to change; pre-ordered items are locked; after that time the whole order
 *   can still be cancelled until the release (as a request by default). Its
 *   "Pre-order released" email waits while a request is open.
 * - WpDevArt Request a Quote: orders from a quote keep their agreed prices
 *   (no item changes); an accepted quote counts its time from the acceptance.
 * - WpDevArt Duplicate & Repeat Orders: orders the store made for a customer
 *   open for changes once the customer has paid them.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Integrations with the other WpDevArt plugins.
 */
class WPDEVART_CEO_Own_Plugins {

	/**
	 * WpDevArt Pre-Orders' order status (without "wc-").
	 */
	const PREORDER_STATUS = 'wda-preordered';

	/**
	 * Id of WpDevArt Pre-Orders' "Pre-order released" customer email.
	 */
	const PREORDER_RELEASED_EMAIL = 'wda_po_customer_released';

	/**
	 * Hook in. Every callback checks that the other plugin (or its data) is
	 * there.
	 */
	public function __construct() {
		// Estimated Delivery Date (before the plugin's emails, priority 10).
		add_action( 'wpdevart_ceo_address_changed', array( $this, 'delivery_after_address' ), 5, 3 );
		add_action( 'wpdevart_ceo_items_changed', array( $this, 'delivery_after_items' ), 5, 3 );
		add_action( 'wpdevart_ceo_paid_change_applied', array( $this, 'delivery_after_paid_change' ), 5, 3 );
		add_filter( 'wpdevart_edd_promise_statuses', array( $this, 'delivery_statuses' ) );

		// Pre-Orders, Request a Quote, Duplicate & Repeat Orders.
		add_filter( 'wpdevart_ceo_open_statuses', array( $this, 'open_statuses' ) );
		add_filter( 'wpdevart_ceo_item_rules', array( $this, 'item_rules' ), 10, 3 );
		add_filter( 'wpdevart_ceo_window_deadline', array( $this, 'quote_deadline' ), 10, 3 );
		add_filter( 'wpdevart_ceo_order_state', array( $this, 'order_state' ), 10, 2 );
		add_action( 'wpdevart_ceo_request_closed', array( $this, 'preorder_after_request' ), 10, 1 );
		add_action( 'wpdevart_ceo_request_approved', array( $this, 'preorder_after_request' ), 10, 1 );
		add_filter( 'woocommerce_email_enabled_' . self::PREORDER_RELEASED_EMAIL, array( $this, 'preorder_released_email' ), 10, 2 );
	}

	/* Detection ------------------------------------------------------------- */

	/**
	 * Whether WpDevArt Pre-Orders is active.
	 *
	 * @return bool
	 */
	public static function preorders_active() {
		return function_exists( 'wda_po_order_has_unreleased_items' );
	}

	/**
	 * Whether an order line is a pre-order that is not released yet.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return bool
	 */
	public static function is_preorder_line( WC_Order_Item_Product $item ) {
		return '' !== (string) $item->get_meta( '_wda_po_release_ts' ) && 'yes' !== $item->get_meta( '_wda_po_released' );
	}

	/**
	 * Whether a product is on pre-order now (WpDevArt Pre-Orders). Pre-Orders
	 * writes its release data on an order line only at checkout, so a line
	 * moved to such a product, or extra units of it on a difference order,
	 * would be handled as a normal item.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return bool
	 */
	public static function is_preorder_product( WC_Product $product ) {
		return self::preorders_active() && function_exists( 'wda_po_is_pre_order' ) && (bool) wda_po_is_pre_order( $product );
	}

	/**
	 * When the unreleased pre-order lines of an order are released: the
	 * earliest release time, 0 when one of them has no date, null when the
	 * order has none.
	 *
	 * @param WC_Order $order Order.
	 * @return int|null
	 */
	public static function release_time( WC_Order $order ) {
		$release = null;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || ! self::is_preorder_line( $item ) ) {
				continue;
			}

			$ts = (int) $item->get_meta( '_wda_po_release_ts' );

			if ( $ts <= 0 ) {
				return 0;
			}

			$release = null === $release ? $ts : min( $release, $ts );
		}

		return $release;
	}

	/**
	 * Until when a pre-order can be cancelled once its normal time is over:
	 * its release, or a year from now for a pre-order without a date. 0 when
	 * that rule does not apply (Pre-Orders inactive, cancelling off or kept to
	 * the normal time, nothing left to release, the release passed).
	 *
	 * @param WC_Order $order Order.
	 * @return int Timestamp, 0 for none.
	 */
	public static function cancel_until( WC_Order $order ) {
		if ( ! self::preorders_active() || 'window' === (string) wpdevart_ceo_get_option( 'preorder_cancel', 'request' ) || ! wpdevart_ceo_is_enabled( 'cancel_enabled' ) ) {
			return 0;
		}

		$release = self::release_time( $order );

		if ( null === $release ) {
			return 0;
		}

		if ( 0 === $release ) {
			return time() + YEAR_IN_SECONDS;
		}

		return $release > time() ? $release : 0;
	}

	/**
	 * Whether an order came from a WpDevArt Request a Quote quote.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_quote( WC_Order $order ) {
		if ( function_exists( 'wpdevart_raq_is_quote' ) ) {
			return (bool) wpdevart_raq_is_quote( $order );
		}

		return '1' === (string) $order->get_meta( '_wpdevart_raq_quote' );
	}

	/**
	 * Whether WpDevArt Duplicate & Repeat Orders made the order (the store
	 * prepared it for the customer).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_repeat_order( WC_Order $order ) {
		return $order->meta_exists( '_wda_dro_created_by' );
	}

	/* Estimated Delivery Date ----------------------------------------------- */

	/**
	 * Work the delivery estimate out again, from the moment it was first
	 * worked out, and note a new date on the order. Only an estimate that
	 * exists and that the store did not set by hand is touched.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function refresh_delivery( WC_Order $order ) {
		if ( ! function_exists( 'wpdevart_edd_get_order_promise' ) || ! function_exists( 'wpdevart_edd_calculate_order_promise' ) ) {
			return;
		}

		$old = wpdevart_edd_get_order_promise( $order );

		if ( ! is_array( $old ) || ! empty( $old['edited'] ) ) {
			return;
		}

		wpdevart_edd_calculate_order_promise( $order, ! empty( $old['at'] ) ? (int) $old['at'] : null );

		$new = wpdevart_edd_get_order_promise( $order );

		if ( is_array( $new ) && (string) $new['text'] !== (string) $old['text'] && '' !== (string) $new['text'] ) {
			WPDEVART_CEO_Order::note(
				$order,
				/* translators: 1: new delivery estimate, 2: previous estimate. */
				sprintf( __( 'Delivery estimate updated after the change: %1$s (was %2$s).', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $new['text'], $old['text'] ),
				/* translators: %s: new delivery estimate. */
				sprintf( __( 'New delivery estimate: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $new['text'] )
			);
		}
	}

	/**
	 * After an address change (the estimate depends on the shipping address,
	 * or on the billing address when the order has no shipping address).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  type, fields, old, changed.
	 * @param string   $actor Who changed it.
	 */
	public function delivery_after_address( $order, $plan = array(), $actor = '' ) {
		unset( $actor );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$type = is_array( $plan ) && isset( $plan['type'] ) ? $plan['type'] : 'shipping';

		if ( 'shipping' === $type || ! $order->has_shipping_address() ) {
			self::refresh_delivery( $order );
		}
	}

	/**
	 * After item changes that apply at once (a change waiting for its payment
	 * is handled when it is paid).
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $result Result.
	 * @param array    $plan   Plan.
	 */
	public function delivery_after_items( $order, $result = array(), $plan = array() ) {
		unset( $result );

		if ( $order instanceof WC_Order && is_array( $plan ) && ( ! empty( $plan['unpaid'] ) || ! empty( $plan['refund_lines'] ) || ! empty( $plan['immediate_swaps'] ) ) ) {
			self::refresh_delivery( $order );
		}
	}

	/**
	 * After a paid change was made.
	 *
	 * @param WC_Order $parent Changed order.
	 * @param WC_Order $child  Difference order.
	 * @param array    $done   What changed.
	 */
	public function delivery_after_paid_change( $parent, $child = null, $done = array() ) {
		unset( $child, $done );

		if ( $parent instanceof WC_Order ) {
			self::refresh_delivery( $parent );
		}
	}

	/**
	 * The plugin's statuses still lead to a delivery: the estimate stays in
	 * the emails, on the thank-you page and in My Account while an order is
	 * open for changes or a request waits for the store.
	 *
	 * @param string[] $statuses Statuses that show the estimate (without wc-).
	 * @return string[]
	 */
	public function delivery_statuses( $statuses ) {
		return array_values( array_unique( array_merge( (array) $statuses, array( WPDEVART_CEO_Statuses::OPEN, WPDEVART_CEO_Statuses::CANCEL_REQUEST, WPDEVART_CEO_Statuses::CHANGE_REQUEST ) ) ) );
	}

	/* Pre-Orders, quotes, repeat orders --------------------------------------- */

	/**
	 * Paid pre-orders wait as "Pre-Ordered": open them like Processing.
	 *
	 * @param string[] $statuses Statuses.
	 * @return string[]
	 */
	public function open_statuses( $statuses ) {
		$statuses = (array) $statuses;

		if ( self::preorders_active() ) {
			$statuses[] = self::PREORDER_STATUS;
		}

		return $statuses;
	}

	/**
	 * Lines of a quote keep their agreed price; pre-ordered lines are managed
	 * by Pre-Orders. Neither can be changed or cancelled on its own; the
	 * whole order can still be cancelled.
	 *
	 * @param array                 $rules Rules.
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param WC_Order              $order Order.
	 * @return array
	 */
	public function item_rules( $rules, $item, $order ) {
		if ( ! is_array( $rules ) || ! $item instanceof WC_Order_Item_Product || ! $order instanceof WC_Order || ! empty( $rules['locked'] ) ) {
			return $rules;
		}

		// Pre-Orders keeps its release data on the line: an unreleased line
		// never moves to another option (its data would stay with the old
		// one), and a pre-order product never gets extra units (they would
		// have none), even with the item lock off.
		$product = $item->get_product();

		if ( self::preorders_active() && self::is_preorder_line( $item ) ) {
			$rules['swap']   = false;
			$rules['qty_up'] = false;
		} elseif ( $product instanceof WC_Product && self::is_preorder_product( $product ) ) {
			$rules['qty_up'] = false;
		}

		$lock = '';

		if ( self::is_quote( $order ) ) {
			$lock = 'quote';
		} elseif ( self::is_preorder_line( $item ) && wpdevart_ceo_is_enabled( 'preorder_lock_items' ) ) {
			$lock = 'pre_order';
		}

		if ( '' === $lock ) {
			return $rules;
		}

		$rules['swap']        = false;
		$rules['qty_up']      = false;
		$rules['qty_down']    = false;
		$rules['cancel_item'] = false;
		$rules['locked']      = $lock;

		return $rules;
	}

	/**
	 * An accepted quote that is not paid yet counts its time from the
	 * acceptance, not from the day the quote was asked for.
	 *
	 * @param int      $deadline Deadline.
	 * @param WC_Order $order    Order.
	 * @param string   $kind     change|cancel.
	 * @return int
	 */
	public function quote_deadline( $deadline, $order, $kind = 'change' ) {
		unset( $kind );

		if ( ! $order instanceof WC_Order || $order->get_date_paid() || ! self::is_quote( $order ) ) {
			return $deadline;
		}

		$accepted = (int) $order->get_meta( '_wpdevart_raq_accepted' );
		$start    = WPDEVART_CEO_Window::start( $order );

		return $accepted > $start ? (int) $deadline + ( $accepted - $start ) : $deadline;
	}

	/**
	 * Repeat orders open once paid; pre-orders can be cancelled until their
	 * release.
	 *
	 * @param array    $state State.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public function order_state( $state, $order ) {
		if ( ! is_array( $state ) || ! $order instanceof WC_Order || empty( $state['eligible'] ) ) {
			return $state;
		}

		// An order the store prepared waits for the customer's payment first:
		// before that, the customer may not even have seen it.
		if ( 'open' === $state['state'] && ! $order->get_date_paid() && self::is_repeat_order( $order ) ) {
			return self::closed( $state );
		}

		if ( self::preorders_active() ) {
			$state = self::preorder_state( $state, $order );
		}

		return $state;
	}

	/**
	 * Pre-order rules: the chosen way of cancelling, and cancelling until the
	 * release once the normal time is over.
	 *
	 * @param array    $state State.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function preorder_state( array $state, WC_Order $order ) {
		$release = self::release_time( $order );
		$setting = (string) wpdevart_ceo_get_option( 'preorder_cancel', 'request' );

		if ( null === $release || 'window' === $setting ) {
			return $state;
		}

		$mode = 'instant' === $setting ? 'instant' : 'request';

		if ( ! $state['unpaid'] ) {
			$state['cancel_mode'] = $mode;
		}

		// Only once the normal time is over, for orders still waiting for the
		// release (not shipped, not closed by the store, nothing to pay).
		if ( 'closed' !== $state['state'] || 'expired' !== $state['closed_reason'] || $state['unpaid'] || $state['unpaid_children'] ) {
			return $state;
		}

		if ( ! $order->has_status( self::PREORDER_STATUS ) || ( $release > 0 && time() >= $release ) || ! wpdevart_ceo_is_enabled( 'cancel_enabled' ) ) {
			return $state;
		}

		// Every line must allow cancelling ("no cancellation" products).
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$rules = WPDEVART_CEO_Window::item_rules( $item, $order );

			if ( empty( $rules['cancel'] ) && 'refunded' !== $rules['locked'] ) {
				return $state;
			}
		}

		$state['state']                = 'open';
		$state['closed_reason']        = '';
		$state['can_cancel']           = true;
		$state['cancel_mode']          = $mode;
		$state['cancel_deadline']      = $release;
		$state['cancel_until_release'] = true;
		$state['release']              = $release;

		return $state;
	}

	/**
	 * A state with nothing the customer can do.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function closed( array $state ) {
		foreach ( array( 'can_cancel', 'can_cancel_items', 'can_edit_shipping', 'can_edit_billing', 'can_edit_note', 'can_edit_items', 'can_all_good' ) as $key ) {
			$state[ $key ] = false;
		}

		$state['state']         = 'closed';
		$state['closed_reason'] = 'status';
		$state['items']         = array();

		return $state;
	}

	/**
	 * A declined or withdrawn request, or an approved change request, puts a
	 * pre-order back to "Pre-Ordered". If its items were released meanwhile
	 * (Pre-Orders marks them whatever the status), let Pre-Orders move it on
	 * as it would have; its "Pre-order released" email goes out then, once.
	 *
	 * @param WC_Order $order Order.
	 */
	public function preorder_after_request( $order ) {
		if ( ! $order instanceof WC_Order || ! is_callable( array( 'WDA_PO_Release', 'maybe_complete_order' ) ) ) {
			return;
		}

		$order = WPDEVART_CEO_Order::get( $order->get_id() );

		if ( $order && $order->has_status( self::PREORDER_STATUS ) && null === self::release_time( $order ) ) {
			WDA_PO_Release::maybe_complete_order( $order );
		}
	}

	/**
	 * Pre-Orders tells the customer "your pre-order is now available" when its
	 * items are released, also for a paid order outside "Pre-Ordered". Not
	 * while the order waits for the store to decide a request (it is sent
	 * once the order moves on after a decline), and not once the plugin
	 * cancelled it.
	 *
	 * @param bool          $enabled Whether the email is on.
	 * @param WC_Order|null $order   Order.
	 * @return bool
	 */
	public function preorder_released_email( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof WC_Order ) {
			return $enabled;
		}

		if ( WPDEVART_CEO_Order::has_request_status( $order ) || WPDEVART_CEO_Changes::cancelled_by_plugin( $order ) ) {
			return false;
		}

		return $enabled;
	}

	/**
	 * The line the customer sees while a pre-order can be cancelled until its
	 * release.
	 *
	 * @param array $state Order state.
	 * @return string Plain text.
	 */
	public static function release_message( array $state ) {
		$release = isset( $state['release'] ) ? (int) $state['release'] : 0;

		return $release > 0
			/* translators: %s: release date. */
			? sprintf( __( 'You can cancel this pre-order until it is released on %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wp_date( (string) get_option( 'date_format' ), $release ) )
			: __( 'You can cancel this pre-order until it is released.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}
}
