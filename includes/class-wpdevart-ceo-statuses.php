<?php
/**
 * The plugin's order statuses: "Open for changes" (the hold), "Cancellation
 * requested" and "Change awaiting approval". All three count as paid, so
 * reports, downloads and "is paid" checks treat them like Processing, while
 * shipping and warehouse tools that pick up Processing orders leave them
 * alone.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the statuses and bridges WooCommerce's emails to them.
 */
class WPDEVART_CEO_Statuses {

	/**
	 * "Open for changes" (without the wc- prefix).
	 */
	const OPEN = 'ceo-open';

	/**
	 * "Cancellation requested".
	 */
	const CANCEL_REQUEST = 'ceo-cancel-req';

	/**
	 * "Change awaiting approval".
	 */
	const CHANGE_REQUEST = 'ceo-change-req';

	/**
	 * WooCommerce's store "Cancelled order" email, for the cancellations it
	 * does not cover (set when the emails load).
	 *
	 * @var WC_Email|null
	 */
	private $cancelled_email = null;

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_filter( 'woocommerce_register_shop_order_post_statuses', array( $this, 'register' ) );
		add_filter( 'wc_order_statuses', array( $this, 'add_to_list' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'paid_statuses' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( $this, 'report_statuses' ) );
		add_filter( 'woocommerce_order_is_download_permitted', array( $this, 'download_permitted' ), 10, 2 );
		add_filter( 'woocommerce_email_actions', array( $this, 'email_actions' ) );
		add_action( 'woocommerce_email', array( $this, 'bridge_emails' ) );
		add_action( 'woocommerce_order_status_' . self::OPEN, array( $this, 'reduce_stock' ) );
		add_action( 'woocommerce_order_status_' . self::OPEN, array( $this, 'grant_downloads' ) );
		add_filter( 'woocommerce_order_fully_refunded_status', array( $this, 'fully_refunded_status' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'request_count_changed' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'request_left' ), 10, 4 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'request_set_by_hand' ), 10, 4 );
	}

	/**
	 * An order entered or left a request status: the Requests menu count
	 * is out of date.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function request_count_changed( $order_id, $from, $to ) {
		$requests = array( self::CANCEL_REQUEST, self::CHANGE_REQUEST );

		if ( in_array( $from, $requests, true ) || in_array( $to, $requests, true ) ) {
			delete_transient( 'wpdevart_ceo_request_count' );
		}
	}

	/**
	 * The store moved an order out of a request status by hand (the status
	 * menu, a bulk action, a full refund): the request is over. The plugin's
	 * own approve, decline and withdraw remove the request before they change
	 * the status, so this only cleans up after the other ways.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 */
	public function request_left( $order_id, $from, $to, $order = null ) {
		$requests = array( self::CANCEL_REQUEST, self::CHANGE_REQUEST );

		if ( ! in_array( $from, $requests, true ) || in_array( $to, $requests, true ) ) {
			return;
		}

		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order || '' === $order->get_meta( WPDEVART_CEO_Order::META_REQUEST ) ) {
			return;
		}

		$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
		$order->save_meta_data();
		$order->add_order_note( __( 'The customer\'s request is closed: the order status was changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		WPDEVART_CEO_Window::flush( $order->get_id() );
	}

	/**
	 * The store put an order into a request status by hand (the status menu,
	 * the REST API): there is no request yet, so one made by the store is
	 * recorded and the Requests screen can approve or decline it. Approving
	 * a cancellation request cancels the order (and refunds what was paid);
	 * a change request set by hand has nothing to apply, so approving or
	 * declining it moves the order back. The plugin's own requests are saved
	 * before their status, so they are left alone. No email is sent.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 */
	public function request_set_by_hand( $order_id, $from, $to, $order = null ) {
		$requests = array( self::CANCEL_REQUEST, self::CHANGE_REQUEST );

		if ( ! in_array( $to, $requests, true ) ) {
			return;
		}

		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order || WPDEVART_CEO_Order::get_request( $order ) || WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return;
		}

		$type   = self::CANCEL_REQUEST === $to ? 'cancel' : 'change';
		$before = '' === (string) $from || in_array( $from, $requests, true ) ? 'processing' : (string) $from;

		$order->update_meta_data(
			WPDEVART_CEO_Order::META_REQUEST,
			array(
				'type'          => $type,
				'status_before' => $before,
				'created'       => time(),
				'by'            => 'admin',
				'data'          => array( 'manual' => true ),
			)
		);
		$order->save_meta_data();
		WPDEVART_CEO_Window::flush( $order->get_id() );

		$order->add_order_note(
			'cancel' === $type
				/* translators: %s: order status, such as "Processing". */
				? sprintf( __( 'Cancellation request set by hand. On the Requests screen, Approve cancels the order (a paid order is refunded) and Decline moves it back to %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wc_get_order_status_name( $before ) )
				/* translators: %s: order status, such as "Processing". */
				: sprintf( __( 'Change request set by hand: there is no change to apply. On the Requests screen, Approve or Decline moves the order back to %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wc_get_order_status_name( $before ) )
		);
	}

	/**
	 * Give access to the downloadable files of an order that waits in the
	 * hold, as WooCommerce does for Processing: the order confirmation sent
	 * now lists them.
	 *
	 * @param int $order_id Order id.
	 */
	public function grant_downloads( $order_id ) {
		if ( 'no' !== get_option( 'woocommerce_downloads_grant_access_after_payment' ) && function_exists( 'wc_downloadable_product_permissions' ) ) {
			wc_downloadable_product_permissions( $order_id );
		}
	}

	/**
	 * The plugin's statuses with their labels.
	 *
	 * @return array Slug (without wc-) => label.
	 */
	public static function labels() {
		return array(
			self::OPEN           => _x( 'Open for changes', 'Order status', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			self::CANCEL_REQUEST => _x( 'Cancellation requested', 'Order status', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			self::CHANGE_REQUEST => _x( 'Change awaiting approval', 'Order status', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
	}

	/**
	 * Register the statuses with WooCommerce (both order storages).
	 *
	 * @param array $statuses Registered statuses: wc-slug => register_post_status() args.
	 * @return array
	 */
	public function register( $statuses ) {
		$counts = array(
			/* translators: %s: number of orders. */
			self::OPEN           => _n_noop( 'Open for changes <span class="count">(%s)</span>', 'Open for changes <span class="count">(%s)</span>', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			/* translators: %s: number of orders. */
			self::CANCEL_REQUEST => _n_noop( 'Cancellation requested <span class="count">(%s)</span>', 'Cancellation requested <span class="count">(%s)</span>', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			/* translators: %s: number of orders. */
			self::CHANGE_REQUEST => _n_noop( 'Change awaiting approval <span class="count">(%s)</span>', 'Change awaiting approval <span class="count">(%s)</span>', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);

		foreach ( self::labels() as $slug => $label ) {
			$statuses[ 'wc-' . $slug ] = array(
				'label'                     => $label,
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'label_count'               => $counts[ $slug ],
			);
		}

		return $statuses;
	}

	/**
	 * Add the statuses to WooCommerce's status list, right after Processing.
	 *
	 * @param array $statuses wc-slug => label.
	 * @return array
	 */
	public function add_to_list( $statuses ) {
		$ours = array();

		foreach ( self::labels() as $slug => $label ) {
			$ours[ 'wc-' . $slug ] = $label;
		}

		$list = array();

		foreach ( (array) $statuses as $key => $label ) {
			$list[ $key ] = $label;

			if ( 'wc-processing' === $key ) {
				$list += $ours;
			}
		}

		// Processing missing (unusual): append.
		return $list + $ours;
	}

	/**
	 * The statuses count as paid.
	 *
	 * @param string[] $statuses Paid statuses (without wc-).
	 * @return string[]
	 */
	public function paid_statuses( $statuses ) {
		return array_values( array_unique( array_merge( (array) $statuses, array_keys( self::labels() ) ) ) );
	}

	/**
	 * Legacy reports count the orders like Processing ones.
	 *
	 * @param string[]|false $statuses Report statuses.
	 * @return string[]|false
	 */
	public function report_statuses( $statuses ) {
		if ( ! is_array( $statuses ) || ! in_array( 'processing', $statuses, true ) ) {
			return $statuses;
		}

		return array_values( array_unique( array_merge( $statuses, array_keys( self::labels() ) ) ) );
	}

	/**
	 * Downloads stay available while an order waits in one of the statuses
	 * (the order is paid).
	 *
	 * @param bool     $permitted Whether downloads are permitted.
	 * @param WC_Order $order     Order.
	 * @return bool
	 */
	public function download_permitted( $permitted, $order ) {
		if ( ! $permitted && $order instanceof WC_Order && $order->has_status( array_keys( self::labels() ) ) && $order->get_date_paid() ) {
			return true;
		}

		return $permitted;
	}

	/**
	 * Status transitions WooCommerce turns into "_notification" email hooks.
	 *
	 * @param string[] $actions Email actions.
	 * @return string[]
	 */
	public function email_actions( $actions ) {
		foreach ( self::email_transitions() as $transition ) {
			$actions[] = 'woocommerce_order_status_' . $transition;
		}

		foreach ( self::other_cancel_statuses() as $status ) {
			$actions[] = 'woocommerce_order_status_' . $status . '_to_cancelled';
		}

		return array_values( array_unique( $actions ) );
	}

	/**
	 * The transitions that need WooCommerce's own emails, with the email ids
	 * each one sends.
	 *
	 * A held order still gets its order confirmation (Processing) and the new
	 * order email (the store had the new order email already when the order
	 * went on hold to wait for its payment); a cancellation from a request or
	 * a hold still gets the Cancelled emails.
	 *
	 * @return array Transition ("from_to_to") => email ids.
	 */
	private static function email_map() {
		$map = array(
			'pending_to_' . self::OPEN   => array( 'customer_processing_order', 'new_order' ),
			'failed_to_' . self::OPEN    => array( 'customer_processing_order', 'new_order' ),
			'on-hold_to_' . self::OPEN   => array( 'customer_processing_order' ),
			'cancelled_to_' . self::OPEN => array( 'customer_processing_order', 'new_order' ),
		);

		foreach ( array_keys( self::labels() ) as $slug ) {
			$map[ $slug . '_to_cancelled' ] = array( 'customer_cancelled_order', 'cancelled_order' );
		}

		return $map;
	}

	/**
	 * Statuses, other than the plugin's own, from which customers can cancel
	 * an order through the plugin: the statuses open for changes, and the
	 * unpaid ones.
	 *
	 * @return string[] Without wc-.
	 */
	private static function other_cancel_statuses() {
		$statuses = array_merge( WPDEVART_CEO_Window::open_statuses(), array( 'pending', 'failed', 'on-hold' ) );

		return array_values( array_diff( array_unique( $statuses ), array_keys( self::labels() ), array( 'cancelled' ) ) );
	}

	/**
	 * The store's "Cancelled order" email for an order the plugin cancels
	 * from a status WooCommerce sends no store email for (for example a
	 * failed payment, a pre-order or a custom status open for changes), also
	 * when WooCommerce sends it later ("Deferred emails").
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order    Order.
	 */
	public function store_cancelled_email( $order_id, $order = null ) {
		if ( $this->cancelled_email && WPDEVART_CEO_Changes::cancelled_by_plugin( $order instanceof WC_Order ? $order : $order_id ) ) {
			$this->cancelled_email->trigger( $order_id, $order );
		}
	}

	/**
	 * Transitions with bridged emails.
	 *
	 * @return string[]
	 */
	private static function email_transitions() {
		return array_keys( self::email_map() );
	}

	/**
	 * Hook WooCommerce's email objects to the bridged transitions.
	 *
	 * @param WC_Emails $mailer Emails controller.
	 */
	public function bridge_emails( $mailer ) {
		if ( ! $mailer instanceof WC_Emails ) {
			return;
		}

		$emails = $mailer->get_emails();
		$by_id  = array();

		foreach ( (array) $emails as $email ) {
			if ( $email instanceof WC_Email ) {
				$by_id[ $email->id ] = $email;
			}
		}

		foreach ( self::email_map() as $transition => $ids ) {
			foreach ( $ids as $id ) {
				if ( isset( $by_id[ $id ] ) && is_callable( array( $by_id[ $id ], 'trigger' ) ) ) {
					add_action( 'woocommerce_order_status_' . $transition . '_notification', array( $by_id[ $id ], 'trigger' ), 10, 2 );
				}
			}
		}

		// The store hears about every cancellation the plugin makes: where
		// WooCommerce has no store email for the transition, send its
		// "Cancelled order" email for the plugin's own cancellations only.
		if ( isset( $by_id['cancelled_order'] ) && is_callable( array( $by_id['cancelled_order'], 'trigger' ) ) ) {
			$this->cancelled_email = $by_id['cancelled_order'];

			foreach ( self::other_cancel_statuses() as $status ) {
				$hook = 'woocommerce_order_status_' . $status . '_to_cancelled_notification';

				if ( false === has_action( $hook, array( $this->cancelled_email, 'trigger' ) ) ) {
					add_action( $hook, array( $this, 'store_cancelled_email' ), 10, 2 );
				}
			}
		}
	}

	/**
	 * Reduce stock when an order enters the hold without passing through
	 * payment_complete() (cash on delivery); the stock flag keeps it once.
	 *
	 * @param int $order_id Order id.
	 */
	public function reduce_stock( $order_id ) {
		if ( function_exists( 'wc_maybe_reduce_stock_levels' ) ) {
			wc_maybe_reduce_stock_levels( $order_id );
		}
	}

	/**
	 * An order the plugin refunds in full because the customer cancelled it
	 * ends as Cancelled, not Refunded.
	 *
	 * @param string|false $status   Status WooCommerce sets after a full refund.
	 * @param int          $order_id Order id.
	 * @return string|false
	 */
	public function fully_refunded_status( $status, $order_id ) {
		$order = WPDEVART_CEO_Order::get( $order_id );

		if ( $order && 'yes' === $order->get_meta( '_wpdevart_ceo_cancelling' ) ) {
			return false; // The cancellation sets the status itself.
		}

		return $status;
	}

	/**
	 * Move every order out of the plugin's statuses (deactivation): held
	 * orders go on to Processing, requests are closed and their orders go
	 * back to the status they had (Processing for an order that was held),
	 * each with a note. Works through the orders in batches of 100 until none
	 * is left in the plugin's statuses.
	 */
	public static function resolve_all() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}

		$known = array_keys( wc_get_order_statuses() );

		foreach ( array_keys( self::labels() ) as $slug ) {
			$seen = array();

			do {
				// An order that could not be moved is skipped, never fetched again.
				$ids = wc_get_orders(
					array(
						'status'  => array( 'wc-' . $slug ),
						'limit'   => 100,
						'type'    => 'shop_order',
						'return'  => 'ids',
						'exclude' => $seen, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- deactivation only: skips the orders already handled, 100 at a time.
					)
				);
				$new = array_diff( array_map( 'absint', (array) $ids ), $seen );

				foreach ( $new as $id ) {
					$seen[] = $id;
					$order  = WPDEVART_CEO_Order::get( $id );

					if ( ! $order ) {
						continue;
					}

					if ( self::OPEN === $slug ) {
						$order->update_status( 'processing', __( 'Released for packing: WpDevArt Cancel & Edit Orders was deactivated.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
						continue;
					}

					$request = WPDEVART_CEO_Order::get_request( $order );
					$back    = $request && ! empty( $request['status_before'] ) ? (string) $request['status_before'] : 'on-hold';

					// A request made while the order was held goes on to
					// Processing; an unknown status waits on hold for the store.
					if ( 0 === strpos( $back, 'ceo-' ) ) {
						$back = 'processing';
					} elseif ( ! in_array( 'wc-' . $back, $known, true ) ) {
						$back = 'on-hold';
					}

					$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
					$order->update_status( $back, __( 'The customer\'s request was not decided: WpDevArt Cancel & Edit Orders was deactivated, so the request is closed and the order went back to its earlier status. Please answer the customer yourself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}
			} while ( $new );
		}
	}
}
