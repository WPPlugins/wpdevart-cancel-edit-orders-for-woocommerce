<?php
/**
 * The hold: new paid orders wait in "Open for changes" instead of
 * Processing while their customer can still change them, then move on to
 * Processing once.
 *
 * The status is chosen before WooCommerce sets Processing (payment and cash
 * on delivery filters), so tools that react to Processing never see the
 * order early. Release has three safety nets: a scheduled action per order,
 * an hourly sweep, and a sweep when a shop manager opens the admin.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hold and release.
 */
class WPDEVART_CEO_Hold {

	/**
	 * Scheduled action that releases one order.
	 */
	const RELEASE_HOOK = 'wpdevart_ceo_release_order';

	/**
	 * Hourly sweep (WP-Cron).
	 */
	const SWEEP_HOOK = 'wpdevart_ceo_sweep';

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'hold_status' ), 50, 3 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this, 'hold_cod' ), 50, 2 );
		add_action( 'woocommerce_order_status_' . WPDEVART_CEO_Statuses::OPEN, array( $this, 'on_held' ), 10, 2 );
		add_action( self::RELEASE_HOOK, array( $this, 'release_scheduled' ) );
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'admin_init', array( $this, 'admin_sweep' ) );
		add_action( 'init', array( $this, 'schedule_sweep' ) );
	}

	/**
	 * Whether new paid orders are held.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return wpdevart_ceo_is_enabled( 'hold_orders' );
	}

	/**
	 * Whether this order should wait in the hold: it needs shipping, it is
	 * not a difference order, and its customer can change it (in test mode
	 * only shop managers can, so only their own orders are held).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function should_hold( WC_Order $order ) {
		if ( ! self::enabled() || WPDEVART_CEO_Order::is_difference_order( $order ) || 'yes' === $order->get_meta( WPDEVART_CEO_Order::META_HELD ) ) {
			return false;
		}

		if ( wpdevart_ceo_is_preview() && ! ( $order->get_customer_id() && user_can( $order->get_customer_id(), wpdevart_ceo_capability( 'settings' ) ) ) ) {
			return false;
		}

		if ( ! $order->needs_shipping_address() && ! self::is_pickup( $order ) ) {
			return false;
		}

		// Subscription orders can't be changed online, and WooCommerce
		// Subscriptions activates a subscription (or records a renewal) only
		// when the order reaches the usual paid status.
		if ( function_exists( 'wcs_order_contains_subscription' ) && ( wcs_order_contains_subscription( $order, 'any' ) || ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) ) ) {
			return false;
		}

		/**
		 * Filter whether a new paid order waits in "Open for changes".
		 *
		 * @param bool     $hold  Whether to hold the order.
		 * @param WC_Order $order Order.
		 */
		return (bool) apply_filters( 'wpdevart_ceo_hold_order', true, $order );
	}

	/**
	 * Whether the order is picked up in store (classic local pickup or the
	 * block checkout's pickup locations).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_pickup( WC_Order $order ) {
		$pickup = (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );

		foreach ( $order->get_shipping_methods() as $method ) {
			if ( in_array( $method->get_method_id(), $pickup, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * After payment, hold the order instead of Processing.
	 *
	 * WooCommerce asks the same filter on every status change, to decide
	 * whether to record the payment date. Only payment_complete() asks while
	 * the order still waits for payment; any other answer stays as it is, so
	 * an order the store moves to Processing or Completed by hand still gets
	 * its payment date.
	 *
	 * @param string        $status   Status WooCommerce sets (processing or completed).
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order    Order.
	 * @return string
	 */
	public function hold_status( $status, $order_id, $order = null ) {
		if ( 'processing' !== $status ) {
			return $status;
		}

		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order || ! $order->has_status( (array) apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order ) ) ) {
			return $status;
		}

		return self::should_hold( $order ) ? WPDEVART_CEO_Statuses::OPEN : $status;
	}

	/**
	 * Cash on delivery orders skip payment_complete(): hold them here.
	 *
	 * @param string   $status Status the gateway sets.
	 * @param WC_Order $order  Order.
	 * @return string
	 */
	public function hold_cod( $status, $order = null ) {
		if ( 'processing' !== $status || ! $order instanceof WC_Order ) {
			return $status;
		}

		return self::should_hold( $order ) ? WPDEVART_CEO_Statuses::OPEN : $status;
	}

	/**
	 * An order entered the hold: remember it and schedule its release.
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order    Order.
	 */
	public function on_held( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order ) {
			return;
		}

		if ( 'yes' !== $order->get_meta( WPDEVART_CEO_Order::META_HELD ) ) {
			$order->update_meta_data( WPDEVART_CEO_Order::META_HELD, 'yes' );
			$order->save_meta_data();
			$order->add_order_note( __( 'Waiting in "Open for changes" while the customer can still change the order. It moves to Processing by itself when that time ends.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		self::schedule_release( $order );
	}

	/**
	 * Schedule (or move) the release of one held order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function schedule_release( WC_Order $order ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$args = array( (int) $order->get_id() );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::RELEASE_HOOK, $args, 'wpdevart-ceo' );
		}

		$when = max( WPDEVART_CEO_Window::deadline( $order, 'change' ), WPDEVART_CEO_Window::deadline( $order, 'cancel' ) ) + 30;

		as_schedule_single_action( $when, self::RELEASE_HOOK, $args, 'wpdevart-ceo' );
	}

	/**
	 * Scheduled release of one order.
	 *
	 * @param int $order_id Order id.
	 */
	public function release_scheduled( $order_id ) {
		$order = WPDEVART_CEO_Order::get( $order_id );

		if ( $order && $order->has_status( WPDEVART_CEO_Statuses::OPEN ) && self::due( $order ) ) {
			self::release( $order, 'expired' );
		} elseif ( $order && $order->has_status( WPDEVART_CEO_Statuses::OPEN ) ) {
			// The window was extended: try again at the new time.
			self::schedule_release( $order );
		}
	}

	/**
	 * Whether a held order's time to change is over.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function due( WC_Order $order ) {
		WPDEVART_CEO_Window::flush( $order->get_id() );

		$state = WPDEVART_CEO_Window::state( $order );

		return 'open' !== $state['state'] || time() >= max( $state['deadline'], $state['cancel_deadline'] );
	}

	/**
	 * Move a held order on to Processing, once.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $reason expired|all_good|admin|shipped.
	 * @return bool Whether it was released.
	 */
	public static function release( WC_Order $order, $reason = 'expired' ) {
		if ( ! $order->has_status( WPDEVART_CEO_Statuses::OPEN ) ) {
			return false;
		}

		$notes = array(
			'expired'  => __( 'Released for packing: the time to change the order ended.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'all_good' => __( 'Released for packing: the customer confirmed that nothing needs changing.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'admin'    => __( 'Released for packing by a shop manager.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'shipped'  => __( 'Released: the order has shipped.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);

		$order->update_status( 'processing', isset( $notes[ $reason ] ) ? $notes[ $reason ] : $notes['expired'] );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::RELEASE_HOOK, array( (int) $order->get_id() ), 'wpdevart-ceo' );
		}

		WPDEVART_CEO_Window::flush( $order->get_id() );

		/**
		 * Fires after a held order moved on to Processing.
		 *
		 * @param WC_Order $order  Order.
		 * @param string   $reason expired|all_good|admin|shipped.
		 */
		do_action( 'wpdevart_ceo_order_released', $order, $reason );

		return true;
	}

	/**
	 * Release every held order whose time is over (up to 50 per run).
	 *
	 * @return int Orders released.
	 */
	public static function sweep() {
		$released = 0;
		$orders   = wc_get_orders(
			array(
				'status'  => array( 'wc-' . WPDEVART_CEO_Statuses::OPEN ),
				'limit'   => 50,
				'orderby' => 'date',
				'order'   => 'ASC',
				'type'    => 'shop_order',
			)
		);

		foreach ( (array) $orders as $order ) {
			if ( $order instanceof WC_Order && self::due( $order ) && self::release( $order, WPDEVART_CEO_Window::is_shipped( $order ) ? 'shipped' : 'expired' ) ) {
				++$released;
			}
		}

		self::sweep_difference_orders();

		return $released;
	}

	/**
	 * Keep difference orders on time when their scheduled jobs are gone (the
	 * plugin was deactivated, or the scheduler lost them): one that still
	 * waits for payment expires once its time to pay is over, and gets its
	 * expiry scheduled again otherwise. After a reactivation, a difference
	 * order paid while the plugin was off gets its change made.
	 *
	 * @return int Difference orders expired or applied.
	 */
	public static function sweep_difference_orders() {
		$done   = 0;
		$unpaid = array();

		// On hold apart, newest first: a payment still clearing (or held for
		// review) may stay on hold for days and must not crowd out the others.
		foreach ( array( array( 'wc-pending', 'wc-failed' ), array( 'wc-on-hold' ) ) as $group ) {
			$unpaid = array_merge(
				$unpaid,
				(array) wc_get_orders(
					array(
						'created_via' => WPDEVART_CEO_Order::CREATED_VIA,
						'status'      => $group,
						'limit'       => array( 'wc-on-hold' ) === $group ? 200 : 50,
						'orderby'     => 'date',
						'order'       => array( 'wc-on-hold' ) === $group ? 'DESC' : 'ASC',
						'type'        => 'shop_order',
					)
				)
			);
		}

		foreach ( $unpaid as $child ) {
			if ( ! $child instanceof WC_Order || ! WPDEVART_CEO_Order::awaits_payment( $child ) ) {
				continue;
			}

			$due  = WPDEVART_CEO_Money::pay_until( $child );
			$args = array( (int) $child->get_id() );

			if ( time() >= $due ) {
				WPDEVART_CEO_Money::expire( $child->get_id() );
				++$done;
			} elseif ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) && ! as_next_scheduled_action( WPDEVART_CEO_Money::EXPIRE_HOOK, $args, 'wpdevart-ceo' ) ) {
				as_schedule_single_action( $due, WPDEVART_CEO_Money::EXPIRE_HOOK, $args, 'wpdevart-ceo' );
			}
		}

		$statuses = array();

		foreach ( wc_get_is_paid_statuses() as $status ) {
			$statuses[] = 'wc-' . $status;
		}

		// A payment that came too late is refunded by a job scheduled at once.
		// If that job is gone (the plugin was deactivated, the scheduler lost
		// it), the payment is still in a paid status: refund it now. Fifteen
		// minutes leave the job its own time to run.
		$refused = wc_get_orders(
			array(
				'created_via'  => WPDEVART_CEO_Order::CREATED_VIA,
				'status'       => $statuses,
				'meta_key'     => '_wpdevart_ceo_refused', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only difference orders, at most 50.
				'meta_compare' => 'EXISTS',
				'limit'        => 50,
				'return'       => 'ids',
				'type'         => 'shop_order',
			)
		);

		foreach ( (array) $refused as $child_id ) {
			$child   = WPDEVART_CEO_Order::get( $child_id );
			$applied = $child ? (int) $child->get_meta( '_wpdevart_ceo_applied' ) : 0;
			$args    = array( (int) $child_id );

			if ( ! $child || '' !== (string) $child->get_meta( '_wpdevart_ceo_refused_done' ) || $applied > time() - 15 * MINUTE_IN_SECONDS || ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( WPDEVART_CEO_Money::REFUSE_HOOK, $args, 'wpdevart-ceo' ) ) ) {
				continue;
			}

			WPDEVART_CEO_Money::refuse_paid( $child_id );
			++$done;
		}

		// Set on deactivation: difference orders paid since then (or whose
		// retry was dropped) were never applied, because no status hook ran.
		$since = (int) get_option( 'wpdevart_ceo_deactivated', 0 );

		if ( $since > 0 ) {
			$paid = wc_get_orders(
				array(
					'created_via' => WPDEVART_CEO_Order::CREATED_VIA,
					'status'      => $statuses,
					'date_paid'   => '>=' . ( $since - HOUR_IN_SECONDS ),
					'limit'       => -1,
					'return'      => 'ids',
					'type'        => 'shop_order',
				)
			);
			$left    = false;
			$applied = 0;

			foreach ( (array) $paid as $child_id ) {
				$child = WPDEVART_CEO_Order::get( $child_id );

				if ( ! $child || '' !== (string) $child->get_meta( '_wpdevart_ceo_applied' ) || ! WPDEVART_CEO_Money::parent_of( $child ) ) {
					continue;
				}

				// At most 50 per run; the next sweep goes on.
				if ( $applied >= 50 || ! WPDEVART_CEO_Money::apply_paid( $child ) ) {
					$left = true;
					continue;
				}

				++$applied;
			}

			$done += $applied;

			if ( ! $left ) {
				delete_option( 'wpdevart_ceo_deactivated' );
			}
		}

		return $done;
	}

	/**
	 * Sweep when a shop manager opens the admin, at most every 5 minutes.
	 */
	public function admin_sweep() {
		if ( wp_doing_ajax() || ! wpdevart_ceo_current_user_can( 'orders' ) || get_transient( 'wpdevart_ceo_swept' ) ) {
			return;
		}

		set_transient( 'wpdevart_ceo_swept', 1, 5 * MINUTE_IN_SECONDS );
		self::sweep();
	}

	/**
	 * Keep the hourly sweep scheduled.
	 */
	public function schedule_sweep() {
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
	}
}
