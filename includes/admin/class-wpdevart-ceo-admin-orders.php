<?php
/**
 * Store-owner tools on WooCommerce's order screens: a "Changes" column and
 * filter in the orders list, and a box on each order with its state and the
 * controls support staff need (close, give more time, release, copy the
 * customer link, approve or decline a request, cancel and refund, linked
 * difference orders). Works with HPOS and the legacy orders screen.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order screens (admin requests only).
 */
class WPDEVART_CEO_Admin_Orders {

	/**
	 * admin-post action of the order box.
	 */
	const ACTION = 'wpdevart_ceo_order_action';

	/**
	 * Query argument of the orders-list filter.
	 */
	const FILTER = 'wpdevart_ceo_filter';

	/**
	 * "Customer can still change" filter: most orders created or paid within
	 * the time to change it looks at.
	 */
	const WINDOW_LIMIT = 1000;

	/**
	 * "Customer can still change" filter: most orders of each other kind
	 * (given more time, waiting for payment, pre-orders) it looks at, newest
	 * first.
	 */
	const OPEN_LIMIT = 200;

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		// Column.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 20 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'column_hpos' ), 20, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'column_legacy' ), 20, 2 );

		// Filter.
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( $this, 'filter_dropdown' ), 20 );
		add_action( 'restrict_manage_posts', array( $this, 'filter_dropdown_legacy' ), 20 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'filter_hpos' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_legacy' ) );

		// Order box.
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 30 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/* Orders list ------------------------------------------------------------ */

	/**
	 * Add the "Changes" column after the status.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$new = array();

		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$new['wpdevart_ceo'] = __( 'Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			}
		}

		if ( ! isset( $new['wpdevart_ceo'] ) ) {
			$new['wpdevart_ceo'] = __( 'Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return $new;
	}

	/**
	 * Column on the HPOS orders screen.
	 *
	 * @param string   $column Column id.
	 * @param WC_Order $order  Order.
	 */
	public function column_hpos( $column, $order ) {
		if ( 'wpdevart_ceo' === $column && $order instanceof WC_Order ) {
			$this->render_badges( $order );
		}
	}

	/**
	 * Column on the legacy orders screen.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Order id.
	 */
	public function column_legacy( $column, $post_id ) {
		if ( 'wpdevart_ceo' !== $column ) {
			return;
		}

		$order = WPDEVART_CEO_Order::get( $post_id );

		if ( $order ) {
			$this->render_badges( $order );
		}
	}

	/**
	 * The badges of one order: changes open, a request, a manual refund, a
	 * difference to pay, or a difference order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_badges( WC_Order $order ) {
		$badges = array();

		if ( WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			$parent = WPDEVART_CEO_Money::parent_of( $order );
			/* translators: %s: order number. */
			$badges[] = array( 'info', $parent ? sprintf( __( 'Pays for #%s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $parent->get_order_number() ) : __( 'Difference order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		} else {
			$state = WPDEVART_CEO_Window::state( $order );

			if ( 'request' === $state['state'] ) {
				$badges[] = array( 'warn', isset( $state['request']['type'] ) && 'cancel' === $state['request']['type'] ? __( 'Cancel request', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Change request', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			} elseif ( 'open' === $state['state'] ) {
				$badges[] = array( 'open', self::open_badge( $order, $state ) );
			}

			if ( $state['unpaid_children'] ) {
				$authorised = false;

				foreach ( $state['unpaid_children'] as $child_id ) {
					$child = WPDEVART_CEO_Order::get( $child_id );

					if ( $child && $child->has_status( 'on-hold' ) && WPDEVART_CEO_Money::is_authorized_only( $child ) ) {
						$authorised = true;
					}
				}

				// A card payment only authorised waits for the store to capture it.
				$badges[] = array( 'info', $authorised ? __( 'Difference authorised: capture it', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Difference unpaid', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			} elseif ( ! empty( $state['clearing_children'] ) ) {
				$badges[] = array( 'info', __( 'Difference payment clearing', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			}
		}

		if ( (float) $order->get_meta( WPDEVART_CEO_Order::META_MANUAL_REFUND ) > 0 ) {
			$badges[] = array( 'error', __( 'Manual refund needed', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		foreach ( $badges as $badge ) {
			echo '<span class="wpdevart-ceo-badge wpdevart-ceo-badge--' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span> ';
		}
	}

	/**
	 * What approving a cancellation request refunds: through the payment
	 * methods, by hand, or both (the order and its difference orders may be
	 * paid with different methods).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  WPDEVART_CEO_Changes::plan_cancel() (refund above 0).
	 * @param bool     $short The short text of the Requests screen.
	 * @return string HTML (amounts from wc_price()).
	 */
	public static function approve_refund_text( WC_Order $order, array $plan, $short = false ) {
		$price   = function ( $amount ) use ( $order ) {
			return wc_price( $amount, array( 'currency' => $order->get_currency() ) );
		};
		$by_hand = min( (float) $plan['refund'], (float) $plan['by_hand'] );
		$auto    = WPDEVART_CEO_Money::round( (float) $plan['refund'] - $by_hand );

		if ( $by_hand <= 0 ) {
			/* translators: %s: amount. */
			return sprintf( $short ? __( 'Approving refunds %s automatically.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Approving refunds %s through the payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $price( $plan['refund'] ) );
		}

		if ( $auto <= 0 ) {
			/* translators: %s: amount. */
			return sprintf( $short ? __( 'Approving: refund %s by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Approving records a refund of %s that you pay back by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $price( $plan['refund'] ) );
		}

		/* translators: 1: amount refunded through the payment method, 2: amount the store pays back by hand. */
		return sprintf( $short ? __( 'Approving refunds %1$s automatically; refund %2$s by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Approving refunds %1$s through the payment method and records %2$s that you pay back by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $price( $auto ), $price( $by_hand ) );
	}

	/**
	 * The cancel arguments of approving a cancellation request, for its
	 * preview (as WPDEVART_CEO_Changes::approve_request() passes them).
	 *
	 * @since API level 2.
	 *
	 * @param array|null $request The open request.
	 * @return array actor, request, by_hand.
	 */
	public static function approval_args( $request ) {
		$data = is_array( $request ) && isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();

		return array(
			'actor'   => 'admin',
			'request' => true,
			'by_hand' => ! empty( $data['manual'] ),
		);
	}

	/**
	 * What ends an open order, for the badge and the order box: a pre-order
	 * that can be cancelled until its release, an unpaid order that can be
	 * cancelled until it is paid (its time to change is over), or the time.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $state Its state (open).
	 * @return string release|paid|time
	 */
	private static function open_end( WC_Order $order, array $state ) {
		if ( ! empty( $state['cancel_until_release'] ) ) {
			return 'release';
		}

		if ( ! empty( $state['waiting'] ) && WPDEVART_CEO_Window::seconds_left( $order ) <= 0 ) {
			return 'paid';
		}

		return 'time';
	}

	/**
	 * The badge text of an open order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $state Its state (open).
	 * @return string
	 */
	private static function open_badge( WC_Order $order, array $state ) {
		switch ( self::open_end( $order, $state ) ) {
			case 'release':
				return __( 'Open · until release', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'paid':
				return __( 'Open · until paid', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		/* translators: %s: time left, such as "23 min". */
		return sprintf( __( 'Open · %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), WPDEVART_CEO_Window::human_left( WPDEVART_CEO_Window::seconds_left( $order ) ) );
	}

	/**
	 * Filter choices.
	 *
	 * @return array
	 */
	private static function filters() {
		return array(
			''       => __( 'All changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'open'   => __( 'Customer can still change', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'req'    => __( 'Waiting for my decision', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'manual' => __( 'Manual refund needed', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
	}

	/**
	 * The current filter value.
	 *
	 * @return string
	 */
	private static function current_filter() {
		$value = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.

		return isset( self::filters()[ $value ] ) ? $value : '';
	}

	/**
	 * The filter dropdown (HPOS screen).
	 */
	public function filter_dropdown() {
		$current = self::current_filter();

		echo '<label class="screen-reader-text" for="wpdevart-ceo-filter">' . esc_html__( 'Filter by changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</label>';
		echo '<select id="wpdevart-ceo-filter" name="' . esc_attr( self::FILTER ) . '">';

		foreach ( self::filters() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}

	/**
	 * The filter dropdown (legacy screen).
	 *
	 * @param string $post_type Post type of the list.
	 */
	public function filter_dropdown_legacy( $post_type ) {
		if ( 'shop_order' === $post_type ) {
			$this->filter_dropdown();
		}
	}

	/**
	 * Arguments for the current filter: status (with wc-), id or meta_query.
	 *
	 * @return array
	 */
	private static function filter_args() {
		switch ( self::current_filter() ) {
			case 'open':
				return array( 'id' => self::open_ids() );

			case 'req':
				return array( 'status' => array( 'wc-' . WPDEVART_CEO_Statuses::CANCEL_REQUEST, 'wc-' . WPDEVART_CEO_Statuses::CHANGE_REQUEST ) );

			case 'manual':
				return array(
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin list filter.
						array(
							'key'     => WPDEVART_CEO_Order::META_MANUAL_REFUND,
							'compare' => 'EXISTS',
						),
					),
				);
		}

		return array();
	}

	/**
	 * Ids of the orders customers can change or cancel right now, exactly as
	 * the badges show them (WPDEVART_CEO_Window::state()). The candidates
	 * come from a few bounded queries: orders created or paid within the
	 * longest time to change, orders given more time, orders waiting for
	 * their payment (they can be cancelled until paid) and pre-orders (they
	 * can be cancelled until their release).
	 *
	 * @return int[] Never empty: array( 0 ) when no order is open.
	 */
	private static function open_ids() {
		$prefix   = function ( $status ) {
			return 'wc-' . $status;
		};
		$since    = time() - max( wpdevart_ceo_get_duration( 'window' ), wpdevart_ceo_get_duration( 'cancel_window' ) );
		$waiting  = array( 'pending', 'failed', 'on-hold' );
		$statuses = array_map( $prefix, array_values( array_unique( array_merge( WPDEVART_CEO_Window::open_statuses(), $waiting ) ) ) );
		$queries  = array(
			array(
				'status'       => $statuses,
				'date_created' => '>' . $since,
				'limit'        => self::WINDOW_LIMIT,
			),
			array(
				'status'    => $statuses,
				'date_paid' => '>' . $since,
				'limit'     => self::WINDOW_LIMIT,
			),
			array(
				'status'       => $statuses,
				'meta_key'     => WPDEVART_CEO_Order::META_EXTEND, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- an admin list filter.
				'meta_compare' => 'EXISTS',
			),
			array( 'status' => array_map( $prefix, $waiting ) ),
		);

		if ( WPDEVART_CEO_Own_Plugins::preorders_active() ) {
			$queries[] = array( 'status' => array( $prefix( WPDEVART_CEO_Own_Plugins::PREORDER_STATUS ) ) );
		}

		$found = array();

		foreach ( $queries as $query ) {
			$result = wc_get_orders(
				array_merge(
					array(
						'type'    => 'shop_order',
						'limit'   => self::OPEN_LIMIT,
						'return'  => 'ids',
						'orderby' => 'date',
						'order'   => 'DESC',
					),
					$query
				)
			);

			$found = array_merge( $found, array_map( 'absint', (array) $result ) );
		}

		$ids = array();

		foreach ( array_unique( $found ) as $id ) {
			$order = $id ? WPDEVART_CEO_Order::get( $id ) : null;

			if ( $order ) {
				$state = WPDEVART_CEO_Window::state( $order );

				if ( 'open' === $state['state'] ) {
					$ids[] = $id;
				}
			}
		}

		return $ids ? $ids : array( 0 );
	}

	/**
	 * The filter's statuses that are also in the list the store is looking at
	 * (All, Processing, Trash...): a filter narrows that list and never shows
	 * orders of another one. In the Trash, WooCommerce offers "Delete
	 * permanently" for every row it shows.
	 *
	 * @param string[]        $statuses Filter statuses (with wc-).
	 * @param string|string[] $current  Statuses of the list (with or without wc-); empty, "all" or "any" for every status.
	 * @return string[] Empty when none of them is left.
	 */
	private static function narrow_statuses( array $statuses, $current ) {
		$current = array_filter( array_map( 'strval', (array) $current ) );

		if ( ! $current || in_array( 'all', $current, true ) || in_array( 'any', $current, true ) ) {
			return $statuses;
		}

		$plain = function ( $status ) {
			return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		};
		$keep  = array_map( $plain, $current );
		$left  = array();

		foreach ( $statuses as $status ) {
			if ( in_array( $plain( $status ), $keep, true ) ) {
				$left[] = $status;
			}
		}

		return $left;
	}

	/**
	 * Apply the filter on the HPOS screen.
	 *
	 * @param array $args Order query arguments.
	 * @return array
	 */
	public function filter_hpos( $args ) {
		$extra = self::filter_args();

		if ( ! $extra ) {
			return $args;
		}

		if ( isset( $extra['status'] ) ) {
			$status = self::narrow_statuses( $extra['status'], isset( $args['status'] ) ? $args['status'] : array() );

			// An empty status list would mean every status.
			if ( $status ) {
				$args['status'] = $status;
			} else {
				$args['id'] = array( 0 );
			}
		}

		if ( isset( $extra['id'] ) && ! ( isset( $args['id'] ) && array( 0 ) === $args['id'] ) ) {
			$args['id'] = $extra['id'];
		}

		if ( isset( $extra['meta_query'] ) ) {
			$args['meta_query'] = array_merge( isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array(), $extra['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin list filter.
		}

		// With no other query arguments WooCommerce counts the orders of the
		// list's statuses for the pagination, not the filtered ones.
		$args['no_found_rows'] = false;

		return $args;
	}

	/**
	 * Apply the filter on the legacy screen.
	 *
	 * @param WP_Query $query Query.
	 */
	public function filter_legacy( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}

		$extra = self::filter_args();

		if ( ! $extra ) {
			return;
		}

		if ( isset( $extra['status'] ) ) {
			$status = self::narrow_statuses( $extra['status'], $query->get( 'post_status' ) );

			if ( $status ) {
				$query->set( 'post_status', $status );
			} else {
				$query->set( 'post__in', array( 0 ) );
			}
		}

		if ( isset( $extra['id'] ) && array( 0 ) !== $query->get( 'post__in' ) ) {
			$query->set( 'post__in', $extra['id'] );
		}

		if ( isset( $extra['meta_query'] ) ) {
			$meta = $query->get( 'meta_query' );

			$query->set( 'meta_query', array_merge( is_array( $meta ) ? $meta : array(), $extra['meta_query'] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin list filter.
		}
	}

	/* Order box -------------------------------------------------------------- */

	/**
	 * Add the box to the order screen (HPOS and legacy).
	 */
	public function add_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box( 'wpdevart-ceo-order', __( 'Cancel & Edit Orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ), array( $this, 'render_box' ), $screen, 'side', 'high' );
	}

	/**
	 * URL of an order-box action.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $do    Action.
	 * @return string
	 */
	private static function action_url( WC_Order $order, $do ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'order'  => $order->get_id(),
					'do'     => $do,
				),
				admin_url( 'admin-post.php' )
			),
			'wpdevart_ceo_order_' . $order->get_id() . '_' . $do
		);
	}

	/**
	 * The box.
	 *
	 * @param WP_Post|WC_Order $object Order (HPOS) or its post (legacy).
	 */
	public function render_box( $object ) {
		$order = $object instanceof WC_Order ? $object : WPDEVART_CEO_Order::get( $object instanceof WP_Post ? $object->ID : 0 );

		if ( ! $order || ! $order->get_id() || 'auto-draft' === $order->get_status() ) {
			echo '<p>' . esc_html__( 'Available once the order is created.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</p>';
			return;
		}

		if ( WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			$parent = WPDEVART_CEO_Money::parent_of( $order );

			echo '<p>';
			if ( $parent ) {
				printf(
					/* translators: %s: linked order number with a link. */
					esc_html__( 'The customer pays this order for a change to order %s. Ship its items together with that order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'<a href="' . esc_url( $parent->get_edit_order_url() ) . '">#' . esc_html( $parent->get_order_number() ) . '</a>'
				);
			} else {
				esc_html_e( 'A difference order of a change.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			}
			echo '</p>';
			return;
		}

		$state  = WPDEVART_CEO_Window::state( $order );
		$manual = (float) $order->get_meta( WPDEVART_CEO_Order::META_MANUAL_REFUND );

		echo '<div class="wpdevart-ceo-orderbox">';

		// State.
		if ( 'request' === $state['state'] && $state['request'] ) {
			$request = $state['request'];
			$data    = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();

			echo '<p><span class="wpdevart-ceo-badge wpdevart-ceo-badge--warn">' . esc_html( 'cancel' === $request['type'] ? __( 'Cancel request', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Change request', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) . '</span></p>';

			if ( ! empty( $data['manual'] ) ) {
				echo '<p class="description">' . esc_html( self::manual_request_text( $request ) ) . '</p>';
			}

			if ( 'cancel' === $request['type'] ) {
				if ( ! empty( $data['reason'] ) ) {
					/* translators: %s: reason. */
					echo '<p>' . esc_html( sprintf( __( 'Reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $data['reason'] ) ) . '</p>';
				}

				if ( ! empty( $data['comment'] ) ) {
					echo '<p><em>' . esc_html( $data['comment'] ) . '</em></p>';
				}

				// What Approve refunds: the approval's own arguments (a request
				// set by hand is the store's cancellation, without a fee).
				$plan = WPDEVART_CEO_Changes::plan_cancel( $order, self::approval_args( $request ) );

				if ( $plan['refund'] > 0 ) {
					echo '<p>' . wp_kses_post( self::approve_refund_text( $order, $plan ) ) . '</p>';
				}
			} elseif ( empty( $data['manual'] ) && ! empty( $data['erased'] ) ) {
				echo '<p>' . esc_html__( 'The customer\'s personal data was erased, so this address change can only be declined.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</p>';
			} elseif ( empty( $data['manual'] ) ) {
				/* translators: %s: new address. */
				echo '<p>' . wp_kses_post( sprintf( __( 'New address: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), WC()->countries->get_formatted_address( isset( $data['fields'] ) ? (array) $data['fields'] : array(), ', ' ) ) ) . '</p>';
				echo '<p class="description">' . esc_html__( 'Shipping and tax are not recalculated when you approve it.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</p>';
			}

			echo '<p class="wpdevart-ceo-orderbox__buttons">';
			echo '<a class="button button-primary" href="' . esc_url( self::action_url( $order, 'approve' ) ) . '">' . esc_html__( 'Approve', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( WPDEVART_CEO_Requests_Screen::url( $order ) ) . '">' . esc_html__( 'Decline…', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a>';
			echo '</p>';
		} elseif ( 'open' === $state['state'] ) {
			echo '<p><span class="wpdevart-ceo-badge wpdevart-ceo-badge--open">' . esc_html__( 'Customer can still change', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</span></p>';

			$end     = self::open_end( $order, $state );
			$release = isset( $state['release'] ) ? (int) $state['release'] : 0;

			if ( 'release' === $end ) {
				$text = $release > 0
					/* translators: %s: release date. */
					? sprintf( __( 'The customer can cancel this pre-order until it is released on %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wp_date( (string) get_option( 'date_format' ), $release ) )
					: __( 'The customer can cancel this pre-order until it is released.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			} elseif ( 'paid' === $end ) {
				$text = __( 'Waiting for payment: the customer can cancel it until it is paid.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			} else {
				$text = sprintf(
					/* translators: 1: time left, 2: date and time. */
					__( '%1$s left (until %2$s). Pack this order after that time.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					WPDEVART_CEO_Window::human_left( WPDEVART_CEO_Window::seconds_left( $order ) ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), max( $state['deadline'], $state['cancel_deadline'] ) )
				);
			}

			echo '<p>' . esc_html( $text ) . '</p>';
		} else {
			/**
			 * Filter the texts of the order box that say why customers cannot
			 * change an order (by closed reason of the order's state).
			 *
			 * @since API level 2.
			 *
			 * @param string[] $reasons Closed reason => text.
			 * @param WC_Order $order   Order.
			 * @param array    $state   Its state (WPDEVART_CEO_Window::state()).
			 */
			$reasons = (array) apply_filters(
				'wpdevart_ceo_closed_reasons',
				array(
					'expired'      => __( 'The time to change has ended.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'shipped'      => __( 'Closed: the order has shipped.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'status'       => __( 'Customers cannot change orders in this status.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'closed_early' => __( 'Changes were closed early.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				),
				$order,
				$state
			);

			echo '<p>' . esc_html( isset( $reasons[ $state['closed_reason'] ] ) ? $reasons[ $state['closed_reason'] ] : __( 'Customers cannot change this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) . '</p>';
		}

		// Manual refund.
		if ( $manual > 0 ) {
			echo '<div class="wpdevart-ceo-orderbox__manual">';
			echo '<p><strong>' . esc_html__( 'Manual refund needed', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</strong><br />';
			/* translators: %s: amount. */
			echo wp_kses_post( sprintf( __( 'Pay %s back to the customer: the payment method could not refund it.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wc_price( $manual, array( 'currency' => $order->get_currency() ) ) ) ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( self::action_url( $order, 'manual_done' ) ) . '">' . esc_html__( 'I refunded it', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a></p>';
			echo '</div>';
		}

		// Difference orders.
		$children = WPDEVART_CEO_Order::children( $order );

		if ( $children ) {
			echo '<p><strong>' . esc_html__( 'Difference orders', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</strong></p><ul class="wpdevart-ceo-orderbox__children">';

			foreach ( $children as $child_id ) {
				$child = WPDEVART_CEO_Order::get( $child_id );

				if ( ! $child ) {
					continue;
				}

				echo '<li><a href="' . esc_url( $child->get_edit_order_url() ) . '">#' . esc_html( $child->get_order_number() ) . '</a> · ' . wp_kses_post( $child->get_formatted_order_total() ) . ' · ' . esc_html( wc_get_order_status_name( $child->get_status() ) );

				if ( $child->has_status( array( 'pending', 'failed' ) ) ) {
					echo '<br /><button type="button" class="button-link wpdevart-ceo-copy" data-copy="' . esc_attr( $child->get_checkout_payment_url() ) . '">' . esc_html__( 'Copy pay link', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</button>';
					echo ' · <a class="wpdevart-ceo-orderbox__danger" href="' . esc_url( self::action_url( $child, 'cancel_child' ) ) . '">' . esc_html__( 'Cancel it', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</a>';
				}

				echo '</li>';
			}

			echo '</ul>';
		}

		// Controls.
		$controls = array();

		if ( 'open' === $state['state'] ) {
			$controls[] = array( 'close', __( 'Close changes now', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			$controls[] = array( 'extend', __( 'Give 24 hours more', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		} elseif ( 'closed' === $state['state'] && in_array( $state['closed_reason'], array( 'expired', 'closed_early' ), true ) && $order->has_status( WPDEVART_CEO_Window::open_statuses() ) ) {
			$controls[] = array( 'extend', __( 'Reopen for 24 hours', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		if ( $order->has_status( WPDEVART_CEO_Statuses::OPEN ) ) {
			$controls[] = array( 'release', __( 'Release for packing', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		if ( $controls || 'open' === $state['state'] ) {
			echo '<p class="wpdevart-ceo-orderbox__buttons">';

			foreach ( $controls as $control ) {
				echo '<a class="button" href="' . esc_url( self::action_url( $order, $control[0] ) ) . '">' . esc_html( $control[1] ) . '</a> ';
			}

			echo '</p>';
		}

		if ( $state['eligible'] && ! $order->has_status( array( 'cancelled', 'refunded', 'completed' ) ) ) {
			$link = WPDEVART_CEO_Links::is_account_order( $order ) ? WPDEVART_CEO_Links::url( $order ) : WPDEVART_CEO_Links::guest_url( $order );

			echo '<p><button type="button" class="button-link wpdevart-ceo-copy" data-copy="' . esc_attr( $link ) . '">' . esc_html__( 'Copy the customer\'s change link', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</button></p>';
		}

		if ( 'request' !== $state['state'] && $order->is_paid() && ! $order->has_status( array( 'cancelled', 'refunded', 'completed' ) ) ) {
			// Cash on delivery not collected yet, or a card payment that is only
			// authorised: no money was taken, so nothing is refunded.
			$no_money = WPDEVART_CEO_Order::is_unpaid( $order ) || WPDEVART_CEO_Money::is_authorized_only( $order );
			$confirm  = $no_money ? __( 'Cancel this order? No payment was taken, so nothing is refunded. This cannot be undone.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Cancel this order and refund the customer? This cannot be undone.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			$label    = $no_money ? __( 'Cancel the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Cancel and refund the order', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			echo '<p><a class="wpdevart-ceo-orderbox__danger" href="' . esc_url( self::action_url( $order, 'cancel_refund' ) ) . '" data-confirm="' . esc_attr( $confirm ) . '">' . esc_html( $label ) . '</a></p>';
		}

		echo '</div>';
	}

	/**
	 * The line about a request the store set by hand (the order status was
	 * chosen on the order screen; no customer asked online).
	 *
	 * @param array $request The request.
	 * @return string Plain text.
	 */
	public static function manual_request_text( array $request ) {
		$before = wc_get_order_status_name( ! empty( $request['status_before'] ) ? (string) $request['status_before'] : 'processing' );

		// A request in the customer's own words (the premium "Need something else?" form).
		if ( ! empty( $request['data']['text'] ) ) {
			return sprintf(
				/* translators: 1: the customer's request, 2: order status, such as "Processing". */
				__( 'The customer asks: “%1$s” Make the change on the order screen, then Approve: the order moves back to %2$s and the customer is told. Decline sends them your message.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				(string) $request['data']['text'],
				$before
			);
		}

		// Such a request after the customer's personal data was erased.
		if ( ! empty( $request['data']['text_erased'] ) ) {
			return sprintf(
				/* translators: %s: order status, such as "Processing". */
				__( 'The customer asked for a change, but their words were erased with their personal data. Approve moves the order back to %s; Decline sends them your message.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				$before
			);
		}

		return isset( $request['type'] ) && 'cancel' === $request['type']
			/* translators: %s: order status, such as "Processing". */
			? sprintf( __( 'Set by hand on the order screen. Approve cancels the order; Decline moves it back to %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $before )
			/* translators: %s: order status, such as "Processing". */
			: sprintf( __( 'Set by hand on the order screen: there is no change to apply. Approve or Decline moves the order back to %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $before );
	}

	/**
	 * Handle an order-box action.
	 */
	public function handle() {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		$do       = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.

		check_admin_referer( 'wpdevart_ceo_order_' . $order_id . '_' . $do );

		if ( ! wpdevart_ceo_current_user_can( 'orders' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$order = WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'This order could not be found.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$result = self::run( $order, $do );

		if ( is_wp_error( $result ) ) {
			// Plain text: a merchant's message may hold a link.
			wpdevart_ceo_add_notice( wp_strip_all_tags( $result->get_error_message() ), 'error' );
		} elseif ( is_string( $result ) && '' !== $result ) {
			wpdevart_ceo_add_notice( $result, 'success' );
		}

		$back = wp_get_referer();

		wp_safe_redirect( $back ? $back : $order->get_edit_order_url() );
		exit;
	}

	/**
	 * Run one order action (also used by the Requests screen).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $do    Action.
	 * @param string   $message Message to the customer (decline).
	 * @return string|WP_Error Success message.
	 */
	public static function run( WC_Order $order, $do, $message = '' ) {
		switch ( $do ) {
			case 'approve':
				$result = WPDEVART_CEO_Changes::approve_request( $order );

				return is_wp_error( $result ) ? $result : __( 'Request approved.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'decline':
				$result = WPDEVART_CEO_Changes::close_request( $order, $message, 'admin' );

				return is_wp_error( $result ) ? $result : __( 'Request declined. The customer was told.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'close':
				$result = WPDEVART_CEO_Changes::all_good( $order, 'admin' );

				return is_wp_error( $result ) ? $result : __( 'Changes closed for this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'extend':
				// Each time (to change, and to cancel when it is separate) gets 24
				// hours more from its own end, or from now when it ended already:
				// an end long past (an order waiting for its payment, a shorter
				// time to change) must not stay in the past.
				$now    = time();
				$extend = max( 0, (int) $order->get_meta( WPDEVART_CEO_Order::META_EXTEND ) );

				if ( ! wpdevart_ceo_is_enabled( 'cancel_same' ) ) {
					$cancel = $order->meta_exists( WPDEVART_CEO_Order::META_EXTEND_CANCEL ) ? max( 0, (int) $order->get_meta( WPDEVART_CEO_Order::META_EXTEND_CANCEL ) ) : $extend;

					$order->update_meta_data( WPDEVART_CEO_Order::META_EXTEND_CANCEL, $cancel + max( 0, $now - WPDEVART_CEO_Window::deadline( $order, 'cancel' ) ) + DAY_IN_SECONDS );
				}

				$order->update_meta_data( WPDEVART_CEO_Order::META_EXTEND, $extend + max( 0, $now - WPDEVART_CEO_Window::deadline( $order, 'change' ) ) + DAY_IN_SECONDS );
				$order->delete_meta_data( WPDEVART_CEO_Order::META_CLOSED );
				$order->save_meta_data();
				WPDEVART_CEO_Window::flush( $order->get_id() );

				if ( $order->has_status( WPDEVART_CEO_Statuses::OPEN ) ) {
					WPDEVART_CEO_Hold::schedule_release( $order );
				}

				$order->add_order_note( __( 'The customer was given 24 hours more to change the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

				$message = __( 'The customer has 24 hours more to change the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

				// A guest's link carries the end it had when the email was sent.
				if ( ! WPDEVART_CEO_Links::is_account_order( $order ) ) {
					$message .= ' ' . __( 'The change link in earlier emails keeps its old end time: send the customer a new one with "Copy the customer\'s change link".', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				}

				return $message;

			case 'release':
				return WPDEVART_CEO_Hold::release( $order, 'admin' ) ? __( 'The order moved to Processing.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : new WP_Error( 'wpdevart_ceo_release', __( 'The order is not on hold.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

			case 'manual_done':
				$order->delete_meta_data( WPDEVART_CEO_Order::META_MANUAL_REFUND );
				$order->save_meta_data();
				$order->add_order_note( __( 'Marked as refunded by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

				return __( 'Marked as refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'cancel_child':
				if ( ! WPDEVART_CEO_Order::is_difference_order( $order ) || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
					return new WP_Error( 'wpdevart_ceo_child', __( 'This difference order cannot be cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$order->update_status( 'cancelled', __( 'Cancelled by a shop manager: the change it paid for was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

				return __( 'Difference order cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			case 'cancel_refund':
				$result = WPDEVART_CEO_Changes::cancel(
					$order,
					array(
						'actor'   => 'admin',
						'approve' => true,
					)
				);

				if ( is_wp_error( $result ) ) {
					return $result;
				}

				$amount = html_entity_decode( wp_strip_all_tags( wc_price( $result['refund'], array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );

				if ( ! empty( $result['manual'] ) ) {
					/* translators: %s: amount. */
					return sprintf( __( 'Order cancelled. Please refund %s to the customer by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $amount );
				}

				if ( ! empty( $result['unpaid'] ) || ! empty( $result['authorized'] ) ) {
					return __( 'Order cancelled. No payment was taken, so nothing was refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				}

				if ( (float) $result['refund'] <= 0 ) {
					return __( 'Order cancelled. Nothing was left to refund.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				}

				/* translators: %s: amount. */
				return sprintf( __( 'Order cancelled and %s refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $amount );
		}

		return new WP_Error( 'wpdevart_ceo_action', __( 'Unknown action.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
	}

	/**
	 * Styles and the copy / confirm helpers on the order screens.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ids    = array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders', wc_get_page_screen_id( 'shop-order' ) );

		if ( ! $screen || ! in_array( $screen->id, $ids, true ) ) {
			return;
		}

		wp_enqueue_style( 'wpdevart-ceo-admin', WPDEVART_CEO_PLUGIN_URL . 'assets/css/wpdevart-ceo-admin.css', array(), wpdevart_ceo_asset_version( 'assets/css/wpdevart-ceo-admin.css' ) );
		wp_enqueue_script( 'wpdevart-ceo-admin-orders', WPDEVART_CEO_PLUGIN_URL . 'assets/js/wpdevart-ceo-admin-orders.js', array(), wpdevart_ceo_asset_version( 'assets/js/wpdevart-ceo-admin-orders.js' ), true );
		wp_localize_script(
			'wpdevart-ceo-admin-orders',
			'wpdevartCeoOrders',
			array( 'copied' => __( 'Copied', 'wpdevart-cancel-edit-orders-for-woocommerce' ) )
		);
	}
}
