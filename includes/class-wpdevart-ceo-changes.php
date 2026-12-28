<?php
/**
 * Every change a customer (or the store, approving a request) can make:
 * cancelling the order, changing items, addresses and the note, "All good",
 * and requests.
 *
 * Each item change is planned first (what changes, what is refunded, what is
 * paid) so the customer sees the result before confirming; applying it plans
 * it again under the order lock, so nothing is applied on stale data.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Change operations (static, no hooks).
 */
class WPDEVART_CEO_Changes {

	/**
	 * Id of the order the plugin is moving to Cancelled right now (0: none).
	 *
	 * @var int
	 */
	private static $cancelling = 0;

	/**
	 * Whether the plugin is cancelling this order right now (WooCommerce's
	 * emails for the status change are being sent).
	 *
	 * @param WC_Order|int $order Order or id.
	 * @return bool
	 */
	public static function is_cancelling( $order ) {
		$id = $order instanceof WC_Order ? $order->get_id() : absint( $order );

		return $id && self::$cancelling === $id;
	}

	/**
	 * Whether the plugin cancelled this order: right now, or earlier and the
	 * order is still Cancelled. WooCommerce sends its Cancelled emails in a
	 * later request when its "Deferred emails" are on.
	 *
	 * @param WC_Order|int $order Order or id.
	 * @return bool
	 */
	public static function cancelled_by_plugin( $order ) {
		if ( self::is_cancelling( $order ) ) {
			return true;
		}

		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( absint( $order ) );

		return $order instanceof WC_Order && $order->has_status( 'cancelled' ) && (int) $order->get_meta( WPDEVART_CEO_Order::META_CANCELLED ) > 0;
	}

	/* Shared --------------------------------------------------------------- */

	/**
	 * Run a callback while holding the order lock.
	 *
	 * @param WC_Order $order    Order.
	 * @param callable $callback Receives the freshly loaded order.
	 * @return mixed|WP_Error
	 */
	private static function locked( WC_Order $order, $callback ) {
		if ( ! WPDEVART_CEO_Lock::acquire( $order->get_id() ) ) {
			return new WP_Error( 'wpdevart_ceo_busy', __( 'This order is being changed right now. Please try again in a moment.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		try {
			$fresh = WPDEVART_CEO_Order::get( $order->get_id() );
			WPDEVART_CEO_Window::flush( $order->get_id() );

			return $fresh ? call_user_func( $callback, $fresh ) : new WP_Error( 'wpdevart_ceo_missing', __( 'The order could not be found.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		} finally {
			WPDEVART_CEO_Lock::release( $order->get_id() );
			WPDEVART_CEO_Window::flush( $order->get_id() );
		}
	}

	/**
	 * Count a change in the summary and mark the checklist milestones.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $actor customer|admin|system.
	 * @param array    $add   Counters to add.
	 */
	private static function record( WC_Order $order, $actor, array $add ) {
		if ( 'customer' === $actor ) {
			$add['self_service'] = isset( $add['self_service'] ) ? $add['self_service'] : 1;
		}

		WPDEVART_CEO_Stats::add( $add, $order->get_currency() );
		wpdevart_ceo_mark_milestone( 'first_change' );

		if ( 'customer' === $actor && ! ( $order->get_customer_id() && user_can( $order->get_customer_id(), wpdevart_ceo_capability( 'settings' ) ) ) ) {
			wpdevart_ceo_mark_milestone( 'first_customer_change' );
		}
	}

	/**
	 * Who made a change, for the order notes.
	 *
	 * @param string $actor customer|admin|system.
	 * @return string
	 */
	private static function actor_label( $actor ) {
		if ( 'admin' === $actor ) {
			$user = wp_get_current_user();

			/* translators: %s: name of the shop manager. */
			return $user && $user->exists() ? sprintf( __( 'by %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $user->display_name ) : __( 'by the store', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return 'system' === $actor ? __( 'automatically', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'by the customer', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Format an amount in the order's currency, as plain text.
	 *
	 * @param WC_Order $order  Order.
	 * @param float    $amount Amount.
	 * @return string
	 */
	public static function money( WC_Order $order, $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Whether the product has enough stock for $qty more units.
	 *
	 * @param WC_Product $product Product.
	 * @param int        $qty     Units.
	 * @return bool
	 */
	private static function has_stock( WC_Product $product, $qty ) {
		if ( ! $product->is_in_stock() ) {
			return false;
		}

		if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
			return true;
		}

		return (int) $product->get_stock_quantity() >= (int) $qty;
	}

	/**
	 * Cancel the difference orders that still wait for payment.
	 *
	 * @param WC_Order $order Parent order.
	 * @param string   $note  Note on each difference order ('' = the default).
	 */
	public static function cancel_unpaid_children( WC_Order $order, $note = '' ) {
		foreach ( WPDEVART_CEO_Order::unpaid_children( $order ) as $child ) {
			$child->update_status( 'cancelled', '' !== $note ? $note : __( 'The change it paid for no longer applies.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}
	}

	/**
	 * Whether a paid difference order can still make its change on the
	 * order: the order has not shipped, it waits in a request or in a status
	 * customers change orders in, changes were not closed early, and (for a
	 * change the customer made) it was paid before the order's time to change
	 * ended.
	 *
	 * @param WC_Order      $parent Changed order.
	 * @param WC_Order|null $child  Difference order (its payment time counts).
	 * @return bool
	 */
	public static function takes_paid_change( WC_Order $parent, $child = null ) {
		if ( WPDEVART_CEO_Order::is_difference_order( $parent ) || WPDEVART_CEO_Window::is_shipped( $parent ) ) {
			return false;
		}

		if ( WPDEVART_CEO_Order::has_request_status( $parent ) ) {
			return true;
		}

		if ( ! $parent->has_status( WPDEVART_CEO_Window::open_statuses() ) || (int) $parent->get_meta( WPDEVART_CEO_Order::META_CLOSED ) > 0 ) {
			return false;
		}

		$pending = $child instanceof WC_Order ? $child->get_meta( WPDEVART_CEO_Order::META_PENDING ) : array();

		if ( is_array( $pending ) && isset( $pending['actor'] ) && 'admin' === $pending['actor'] ) {
			return true;
		}

		$paid = $child instanceof WC_Order && $child->get_date_paid() ? $child->get_date_paid()->getTimestamp() : time();

		return $paid < max( WPDEVART_CEO_Window::deadline( $parent, 'change' ), WPDEVART_CEO_Window::deadline( $parent, 'cancel' ) );
	}

	/* Cancel --------------------------------------------------------------- */

	/**
	 * Refund lines of a whole-order cancellation: everything not refunded
	 * yet (products, shipping, fees), as the store's refund rules allow. The
	 * preview and the cancellation use the same lines.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  Cancel arguments (actor, request, by_hand...); empty for the customer's preview.
	 * @return array Item id => refund line.
	 */
	public static function cancel_lines( WC_Order $order, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'actor'   => 'customer',
				'request' => false,
				'by_hand' => false,
			)
		);

		/**
		 * Filter the refund lines of a whole-order cancellation (shipping kept,
		 * a cancellation fee taken off...).
		 *
		 * @since API level 2.
		 *
		 * @param array    $lines Item id => qty, refund_total, refund_tax.
		 * @param WC_Order $order Order.
		 * @param array    $args  Cancel arguments: actor (customer|admin|system), request (approving the customer's request), by_hand.
		 */
		$lines = apply_filters( 'wpdevart_ceo_cancel_refund_lines', WPDEVART_CEO_Money::full_refund_lines( $order ), $order, $args );

		return is_array( $lines ) ? $lines : WPDEVART_CEO_Money::full_refund_lines( $order );
	}

	/**
	 * What cancelling the order does right now (for the confirmation screen).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  Cancel arguments for the refund lines (see cancel_lines(); since API level 2): empty for the customer's confirmation; the store's preview of an approval passes actor admin, request true and by_hand.
	 * @return array mode (unpaid|instant|request), refund (amount, paid difference orders included), manual (bool), by_hand (amount of the refund paid back by hand, whatever the mode; 0 when the payment methods refund it all), authorized (bool), unpaid (bool: no money was taken), children (difference order id => amount refunded).
	 */
	public static function plan_cancel( WC_Order $order, array $args = array() ) {
		$state = WPDEVART_CEO_Window::state( $order );

		// Unpaid orders cancel at once when the store allows it; otherwise
		// (cash on delivery with "cancel at once" off) they follow the
		// store's cancel mode, but nothing is ever refunded for them.
		$mode = $state['unpaid'] && ( wpdevart_ceo_is_enabled( 'cancel_unpaid' ) || ! WPDEVART_CEO_Order::is_cod( $order ) ) ? 'unpaid' : $state['cancel_mode'];

		$authorized = ! $state['unpaid'] && WPDEVART_CEO_Money::is_authorized_only( $order );
		$refund     = $state['unpaid'] || $authorized ? 0.0 : min( (float) $order->get_remaining_refund_amount(), WPDEVART_CEO_Money::lines_total( self::cancel_lines( $order, $args ) ) );
		$manual     = ! $authorized && $refund > 0 && ! WPDEVART_CEO_Money::gateway_can_refund( $order );
		$by_hand    = $manual ? $refund : 0.0;
		$children   = array();

		// Paid difference orders (a dearer option, more units) are refunded
		// and cancelled with the order.
		foreach ( WPDEVART_CEO_Order::paid_children( $order ) as $child ) {
			$amount = min( (float) $child->get_remaining_refund_amount(), WPDEVART_CEO_Money::lines_total( WPDEVART_CEO_Money::full_refund_lines( $child ) ) );

			$children[ $child->get_id() ] = max( 0, $amount );
			$refund                      += max( 0, $amount );

			if ( $amount > 0 && ( WPDEVART_CEO_Money::is_authorized_only( $child ) || ! WPDEVART_CEO_Money::gateway_can_refund( $child ) ) ) {
				$manual   = true;
				$by_hand += $amount;
			}
		}

		$plan = array(
			'mode'       => $mode,
			'refund'     => WPDEVART_CEO_Money::round( $refund ),
			'manual'     => 'instant' === $mode && $manual,
			'by_hand'    => WPDEVART_CEO_Money::round( $by_hand ),
			'authorized' => $authorized,
			'unpaid'     => (bool) $state['unpaid'],
			'children'   => $children,
			'notes'      => array(),
		);

		/**
		 * Filter what cancelling an order does (the confirmation screen). Add
		 * plain-text lines to "notes" to show them under the refund.
		 *
		 * @since API level 2.
		 *
		 * @param array    $plan  See above.
		 * @param WC_Order $order Order.
		 */
		$filtered = apply_filters( 'wpdevart_ceo_cancel_plan', $plan, $order );

		return is_array( $filtered ) ? $filtered : $plan;
	}

	/**
	 * Cancel an order: at once (unpaid orders, instant mode, or the store
	 * approving a request) or as a request.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $args  reason, comment, actor (customer|admin|system), approve (bool: the store cancels, no window check), request (bool: approving the open request, which must still be open), by_hand (bool: that request was set by hand by the store, not asked for by the customer), expect_refund (the refund the customer confirmed, null = not checked; another amount returns an error and nothing changes).
	 * @return array|WP_Error result: done (cancelled|requested), refund (paid difference orders included), manual.
	 */
	public static function cancel( WC_Order $order, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'reason'        => '',
				'comment'       => '',
				'actor'         => 'customer',
				'approve'       => false,
				'request'       => false,
				'by_hand'       => false,
				'expect_refund' => null,
			)
		);

		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $args ) {
				// A second "Cancel and refund" (another tab, the back button)
				// must not cancel, count and email again.
				if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
					return new WP_Error( 'wpdevart_ceo_done', __( 'This order is already cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$state = WPDEVART_CEO_Window::state( $order );

				if ( ! $args['approve'] && ( 'open' !== $state['state'] || ! $state['can_cancel'] ) ) {
					return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
				}

				if ( $args['request'] ) {
					$open = self::open_request( $order );

					if ( is_wp_error( $open ) ) {
						return $open;
					}
				}

				$plan = self::plan_cancel( $order, $args );

				// The refund changed since the customer's confirmation (a fee
				// step started, the store refunded something): never cancel for
				// an amount they did not see.
				if ( 'customer' === $args['actor'] && ! $args['approve'] && null !== $args['expect_refund'] && abs( (float) $args['expect_refund'] - (float) $plan['refund'] ) > 0.01 ) {
					return new WP_Error( 'wpdevart_ceo_changed', __( 'The refund changed in the meantime. Please check it again before you cancel.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$reason  = sanitize_text_field( (string) $args['reason'] );
				$comment = sanitize_textarea_field( (string) $args['comment'] );
				$by      = self::actor_label( $args['actor'] );

				if ( 'request' === $plan['mode'] && ! $args['approve'] && 'customer' === $args['actor'] ) {
					return self::create_request(
						$order,
						'cancel',
						array(
							'reason'  => $reason,
							'comment' => $comment,
						),
						$args['actor']
					);
				}

				$note = sprintf(
					/* translators: 1: who cancelled, 2: the reason (may be empty). */
					__( 'Order cancelled %1$s.%2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					$by,
					( '' !== $reason ? ' ' . sprintf( /* translators: %s: reason. */ __( 'Reason: %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $reason ) : '' ) . ( '' !== $comment ? ' ' . sprintf( /* translators: %s: customer's comment. */ __( 'Comment: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $comment ) : '' )
				);

				self::cancel_unpaid_children( $order );

				$result = array(
					'done'       => 'cancelled',
					'refund'     => 0.0,
					'manual'     => false,
					'authorized' => ! empty( $plan['authorized'] ),
					'unpaid'     => $plan['unpaid'],
				);

				if ( ! $plan['unpaid'] && ! $plan['authorized'] ) {
					// Refund first (quietly: the Cancelled email lists the refund),
					// then cancel, which puts the items back in stock.
					$order->update_meta_data( '_wpdevart_ceo_cancelling', 'yes' );
					$order->save_meta_data();

					$lines = self::cancel_lines( $order, $args );

					/**
					 * Pay a cancellation's refund another way (store credit, for
					 * example): return an array shaped like
					 * WPDEVART_CEO_Money::refund()'s result (refund, amount,
					 * manual, error; extra keys are added to the cancel result),
					 * or null to refund through the payment method.
					 *
					 * @since API level 2.
					 *
					 * @param array|null $refund Null.
					 * @param WC_Order   $order  Order.
					 * @param array      $lines  Refund lines.
					 * @param array      $args   Cancel arguments.
					 */
					$refund = apply_filters( 'wpdevart_ceo_cancel_refund', null, $order, $lines, $args );

					if ( ! is_array( $refund ) || ! array_key_exists( 'refund', $refund ) ) {
						$refund = WPDEVART_CEO_Money::refund( $order, $lines, __( 'Order cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ), false );
					}

					$result['refund'] = $refund['refund'] ? (float) $refund['amount'] : 0.0;
					$result['manual'] = ! empty( $refund['manual'] );

					foreach ( array_diff_key( $refund, array_flip( array( 'refund', 'amount', 'manual', 'error' ) ) ) as $key => $value ) {
						if ( ! isset( $result[ $key ] ) ) {
							$result[ $key ] = $value;
						}
					}

					$refund['error'] = isset( $refund['error'] ) ? (string) $refund['error'] : '';

					if ( ! $refund['refund'] && '' !== $refund['error'] ) {
						$order->add_order_note(
							/* translators: %s: error message. */
							sprintf( __( 'The refund could not be recorded: %s. Please refund the customer yourself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $refund['error'] )
						);
					}
				}

				// Paid difference orders go with it: refunded (the Cancelled
				// email lists the whole refund), then cancelled, which puts
				// their items back in stock.
				foreach ( WPDEVART_CEO_Order::paid_children( $order ) as $child ) {
					$child->update_meta_data( '_wpdevart_ceo_cancelling', 'yes' );
					$child->save_meta_data();

					$refund = WPDEVART_CEO_Money::refund( $child, WPDEVART_CEO_Money::full_refund_lines( $child ), __( 'Order cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ), false );
					$amount = $refund['refund'] ? (float) $refund['amount'] : 0.0;

					$result['refund'] += $amount;
					$result['manual']  = $result['manual'] || $refund['manual'];

					if ( ! $refund['refund'] && '' !== $refund['error'] ) {
						/* translators: %s: error message. */
						$child->add_order_note( sprintf( __( 'The refund could not be recorded: %s. Please refund the customer yourself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $refund['error'] ) );
					}

					$child = WPDEVART_CEO_Order::get( $child->get_id() );
					/* translators: %s: number of the cancelled order. */
					$child->update_status( 'cancelled', sprintf( __( 'Cancelled together with order #%s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() ) );
					$child->delete_meta_data( '_wpdevart_ceo_cancelling' );
					$child->save_meta_data();

					$order->add_order_note(
						$amount > 0
							/* translators: 1: difference order number, 2: amount refunded. */
							? sprintf( __( 'Difference order #%1$s was cancelled with this order (%2$s refunded).', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number(), self::money( $child, $amount ) )
							/* translators: %s: difference order number. */
							: sprintf( __( 'Difference order #%s was cancelled with this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number() )
					);
				}

				$result['refund'] = WPDEVART_CEO_Money::round( $result['refund'] );

				$order = WPDEVART_CEO_Order::get( $order->get_id() );
				$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );

				// The reason is saved first: WooCommerce's store email shows it.
				if ( '' !== $reason ) {
					$order->update_meta_data( '_wpdevart_ceo_cancel_reason', $reason );
				}

				// Kept with the order: WooCommerce's Cancelled emails may be
				// sent in a later request ("Deferred emails").
				$order->update_meta_data( WPDEVART_CEO_Order::META_CANCELLED, time() );

				self::$cancelling = $order->get_id();

				try {
					$order->update_status( 'cancelled', $note );
				} finally {
					self::$cancelling = 0;
				}

				$order->delete_meta_data( '_wpdevart_ceo_cancelling' );
				$order->save_meta_data();

				self::record(
					$order,
					$args['actor'],
					array(
						'cancelled' => 1,
						'refunded'  => $result['refund'],
					)
				);

				/**
				 * Fires after an order was cancelled by the plugin.
				 *
				 * @param WC_Order $order  Order (cancelled).
				 * @param array    $result refund (amount), manual (bool).
				 * @param array    $args   reason, comment, actor, approve, request (approving a request), by_hand (a request the store set by hand).
				 */
				do_action( 'wpdevart_ceo_order_cancelled', $order, $result, $args );

				return $result;
			}
		);
	}

	/* Items ---------------------------------------------------------------- */

	/**
	 * Plan item changes.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $changes Item id => array( qty => new quantity (0 = cancel the item), variation_id => new variation (0 = keep) ).
	 * @param bool     $approve Whether the store makes the change (no window check).
	 * @return array|WP_Error Plan: changes, lines (per item), refund_lines, refund, restock, immediate_swaps, pending_swaps, adds, fees, charge, summary, unpaid, approve (bool: the store makes the change; since API level 2).
	 */
	public static function plan_items( WC_Order $order, array $changes, $approve = false ) {
		$state = WPDEVART_CEO_Window::state( $order );

		if ( ! $approve && ( 'open' !== $state['state'] || ! $state['can_edit_items'] ) ) {
			return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
		}

		$plan = array(
			'changes'         => array(),
			'refund_lines'    => array(),
			'refund'          => 0.0,
			'restock'         => array(),
			'immediate_swaps' => array(),
			'pending_swaps'   => array(),
			'adds'            => array(),
			'fees'            => array(),
			'charge'          => 0.0,
			'summary'         => array(),
			'unpaid'          => $state['unpaid'],
			'cancelled_items' => 0,
			// The store's own change (the add-on's order editor): its refund
			// rules leave fees off.
			'approve'         => (bool) $approve,
		);

		$foreign    = $order->get_currency() !== get_woocommerce_currency();
		$kept       = 0;
		$touched    = 0;
		$paid_swaps = WPDEVART_CEO_Order::paid_swap_items( $order );
		$token      = function ( $item_id ) {
			// Stands for the line's refund in the summary until the refund is
			// final (it can still be capped below).
			return '{{wpdevart-ceo-refund:' . (int) $item_id . '}}';
		};

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$left = WPDEVART_CEO_Money::qty_left( $order, $item );

			if ( $left <= 0 ) {
				continue;
			}

			$rules  = isset( $state['items'][ $item_id ] ) ? $state['items'][ $item_id ] : WPDEVART_CEO_Window::item_rules( $item, $order );
			$change = isset( $changes[ $item_id ] ) && is_array( $changes[ $item_id ] ) ? $changes[ $item_id ] : array();
			$qty    = isset( $change['qty'] ) && is_numeric( $change['qty'] ) ? max( 0, (int) $change['qty'] ) : $left;
			$to_var = isset( $change['variation_id'] ) ? absint( $change['variation_id'] ) : 0;
			$name   = $item->get_name();

			if ( $to_var && $to_var === (int) $item->get_variation_id() ) {
				$to_var = 0;
			}

			if ( $qty > 0 ) {
				++$kept;
			}

			if ( ! $to_var && $qty === $left ) {
				continue;
			}

			++$touched;

			// The line's new option was paid for on a difference order: only
			// more units, or cancelling the whole order (which refunds both).
			if ( isset( $paid_swaps[ $item_id ] ) && ( $to_var || $qty < $left ) ) {
				return new WP_Error( 'wpdevart_ceo_locked', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
			}

			// Size or colour.
			if ( $to_var ) {
				if ( $qty !== $left ) {
					/* translators: %s: product name. */
					return new WP_Error( 'wpdevart_ceo_one_at_a_time', sprintf( __( '%s: change the option or the quantity, one at a time.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name ) );
				}

				if ( ! $approve && empty( $rules['swap'] ) ) {
					return new WP_Error( 'wpdevart_ceo_locked', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
				}

				$old = $item->get_product();
				$new = wc_get_product( $to_var );

				// A pre-order option (WpDevArt Pre-Orders) gets its release data
				// only at checkout, so a line moved to it would ship as a normal
				// item.
				if ( ! $new instanceof WC_Product_Variation || ! $old instanceof WC_Product || (int) $new->get_parent_id() !== (int) $old->get_parent_id() || ! $new->is_purchasable() || ! $new->variation_is_visible() || WPDEVART_CEO_Own_Plugins::is_preorder_product( $new ) ) {
					return new WP_Error( 'wpdevart_ceo_variation', __( 'That option is not available.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				foreach ( $new->get_variation_attributes( false ) as $value ) {
					if ( '' === (string) $value ) {
						return new WP_Error( 'wpdevart_ceo_variation', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
					}
				}

				if ( ! self::has_stock( $new, $left ) ) {
					/* translators: %s: product name with its option. */
					return new WP_Error( 'wpdevart_ceo_stock', sprintf( __( '%s is out of stock.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $new->get_name() ) );
				}

				$old_price = (float) wc_get_price_excluding_tax( $old );
				$new_price = (float) wc_get_price_excluding_tax( $new );

				// An order in another currency: both prices in its currency, when
				// a rate is known (same-price options need none).
				if ( $foreign ) {
					$old_order = WPDEVART_CEO_Money::order_price( $order, $old_price, $old );
					$new_order = WPDEVART_CEO_Money::order_price( $order, $new_price, $new );

					if ( null !== $old_order && null !== $new_order ) {
						$old_price = $old_order;
						$new_price = $new_order;
					} elseif ( abs( WPDEVART_CEO_Money::round( $new_price - $old_price ) ) > 0 ) {
						return new WP_Error( 'wpdevart_ceo_currency', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
					}
				}

				// From what is still paid for the line: never more back than was
				// paid, never a charge for a sale or coupon that ended.
				$amount = WPDEVART_CEO_Money::swap_amount( $order, $item, $old_price, $new_price );
				$label  = wc_get_formatted_variation( $new, true, false, false );

				$plan['changes'][ $item_id ] = array(
					'type'         => 'swap',
					'variation_id' => $new->get_id(),
					'diff'         => $amount,
				);

				if ( $plan['unpaid'] || abs( $amount ) < 0.005 ) {
					$plan['immediate_swaps'][ $item_id ] = $new->get_id();
					/* translators: 1: product name, 2: new option such as "Size: L". */
					$plan['summary'][] = sprintf( __( '%1$s: changed to %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $label );
				} elseif ( $amount < 0 ) {
					$plan['immediate_swaps'][ $item_id ] = $new->get_id();
					$plan['refund_lines'][ $item_id ]     = WPDEVART_CEO_Money::amount_refund_line( $item, -$amount );
					/* translators: 1: product name, 2: new option, 3: amount refunded. */
					$plan['summary'][] = sprintf( __( '%1$s: changed to %2$s (%3$s back)', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $label, $token( $item_id ) );
				} else {
					$plan['pending_swaps'][ $item_id ] = $new->get_id();
					$plan['fees'][]                    = array(
						/* translators: 1: product name, 2: new option. */
						'name'      => sprintf( __( 'Price difference: %1$s → %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $label ),
						'amount'    => $amount,
						'tax_class' => $item->get_tax_class(),
						'taxable'   => 'taxable' === $item->get_tax_status(),
						'item_id'   => $item_id,
					);
					/* translators: 1: product name, 2: new option. */
					$plan['summary'][] = sprintf( __( '%1$s: changed to %2$s once the difference is paid', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $label );
				}

				continue;
			}

			// Fewer units or the whole item.
			if ( $qty < $left ) {
				if ( ! $approve && ( 0 === $qty ? empty( $rules['cancel_item'] ) : empty( $rules['qty_down'] ) ) ) {
					return new WP_Error( 'wpdevart_ceo_locked', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
				}

				$remove = $left - $qty;

				$plan['changes'][ $item_id ] = array(
					'type' => 0 === $qty ? 'remove' : 'decrease',
					'qty'  => $qty,
				);
				$plan['restock'][ $item_id ] = $remove;

				if ( 0 === $qty ) {
					++$plan['cancelled_items'];
				}

				if ( $plan['unpaid'] ) {
					$plan['summary'][] = 0 === $qty
						/* translators: %s: product name. */
						? sprintf( __( '%s: removed', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name )
						/* translators: 1: product name, 2: old quantity, 3: new quantity. */
						: sprintf( __( '%1$s: quantity %2$s → %3$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $left, $qty );
				} else {
					$plan['refund_lines'][ $item_id ] = WPDEVART_CEO_Money::unit_refund_line( $order, $item, $remove );
					$back                             = $token( $item_id );
					$plan['summary'][]                = 0 === $qty
						/* translators: 1: product name, 2: amount refunded. */
						? sprintf( __( '%1$s: removed (%2$s back)', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $back )
						/* translators: 1: product name, 2: old quantity, 3: new quantity, 4: amount refunded. */
						: sprintf( __( '%1$s: quantity %2$s → %3$s (%4$s back)', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $left, $qty, $back );
				}

				continue;
			}

			// More units.
			if ( ! $approve && empty( $rules['qty_up'] ) ) {
				return new WP_Error( 'wpdevart_ceo_locked', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
			}

			$product = $item->get_product();
			$add     = $qty - $left;

			// Extra units of a pre-order (WpDevArt Pre-Orders) would miss its
			// release data.
			if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || WPDEVART_CEO_Own_Plugins::is_preorder_product( $product ) ) {
				return new WP_Error( 'wpdevart_ceo_product', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
			}

			$unit = WPDEVART_CEO_Money::order_price( $order, (float) wc_get_price_excluding_tax( $product ), $product );

			if ( null === $unit ) {
				return new WP_Error( 'wpdevart_ceo_currency', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
			}

			$max = $product->get_max_purchase_quantity();

			if ( $max > 0 && $qty > $max ) {
				/* translators: 1: product name, 2: largest quantity. */
				return new WP_Error( 'wpdevart_ceo_max', sprintf( __( '%1$s: at most %2$s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, number_format_i18n( $max ) ) );
			}

			if ( ! self::has_stock( $product, $add ) ) {
				/* translators: %s: product name. */
				return new WP_Error( 'wpdevart_ceo_stock', sprintf( __( 'There is not enough stock of %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name ) );
			}

			$unit = WPDEVART_CEO_Money::round( $unit );

			$plan['changes'][ $item_id ] = array(
				'type' => 'increase',
				'qty'  => $qty,
				'unit' => $unit,
			);
			$plan['adds'][ $item_id ]    = $add;
			$plan['summary'][]           = $plan['unpaid']
				/* translators: 1: product name, 2: old quantity, 3: new quantity. */
				? sprintf( __( '%1$s: quantity %2$s → %3$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $left, $qty )
				/* translators: 1: product name, 2: old quantity, 3: new quantity. */
				: sprintf( __( '%1$s: quantity %2$s → %3$s once the difference is paid', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $name, $left, $qty );
		}

		if ( ! $touched ) {
			return new WP_Error( 'wpdevart_ceo_nothing', __( 'Nothing was changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		if ( ! $kept ) {
			return new WP_Error( 'wpdevart_ceo_all', __( 'To remove every item, cancel the whole order instead.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		// Never more than the order has left to refund (after a refund the
		// store made without lines): the lines are scaled down to it.
		$remaining = max( 0, (float) $order->get_remaining_refund_amount() );

		if ( $plan['refund_lines'] && WPDEVART_CEO_Money::lines_total( $plan['refund_lines'] ) > $remaining ) {
			$plan['refund_lines'] = WPDEVART_CEO_Money::scale_lines( $plan['refund_lines'], $remaining );
		}

		$plan['refund'] = WPDEVART_CEO_Money::lines_total( $plan['refund_lines'] );

		foreach ( $plan['summary'] as $index => $text ) {
			foreach ( $plan['refund_lines'] as $item_id => $line ) {
				$text = str_replace( $token( $item_id ), self::money( $order, WPDEVART_CEO_Money::lines_total( array( $line ) ) ), $text );
			}

			$plan['summary'][ $index ] = $text;
		}

		// What the customer pays: what the difference order will cost, taxed
		// as WooCommerce taxes it.
		if ( ! $plan['unpaid'] && ( $plan['adds'] || $plan['fees'] ) ) {
			$plan['charge'] = WPDEVART_CEO_Money::difference_total( $order, self::add_lines( $order, $plan['adds'] ), $plan['fees'] );
		}

		/**
		 * Filter a planned item change before it is shown or applied.
		 *
		 * @param array    $plan    Plan.
		 * @param WC_Order $order   Order.
		 * @param array    $changes Requested changes.
		 */
		return apply_filters( 'wpdevart_ceo_items_plan', $plan, $order, $changes );
	}

	/**
	 * Product lines of the difference order for planned extra units.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $adds  Item id => extra units.
	 * @return array[] product (WC_Product), qty.
	 */
	private static function add_lines( WC_Order $order, array $adds ) {
		$lines = array();

		foreach ( $adds as $item_id => $add ) {
			$item = $order->get_item( $item_id );

			if ( $item instanceof WC_Order_Item_Product && $item->get_product() ) {
				$line = array(
					'product' => $item->get_product(),
					'qty'     => (int) $add,
				);

				// An order in another currency: the unit price in its currency
				// (plan_items() refused the change when no rate is known).
				if ( $order->get_currency() !== get_woocommerce_currency() ) {
					$price = WPDEVART_CEO_Money::order_price( $order, (float) wc_get_price_excluding_tax( $item->get_product() ), $item->get_product() );

					if ( null !== $price ) {
						$line['price'] = $price;
					}
				}

				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * Apply item changes, planned again under the lock.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $changes  Item id => array( qty, variation_id ).
	 * @param array    $args     actor (customer|admin), approve (bool), expect_refund / expect_charge (amounts the customer confirmed).
	 * @return array|WP_Error result: summary, refund, manual, child (WC_Order|null), pay_url, now (something changed at once; false when the whole change waits for the difference to be paid).
	 */
	public static function apply_items( WC_Order $order, array $changes, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'actor'         => 'customer',
				'approve'       => false,
				'expect_refund' => null,
				'expect_charge' => null,
			)
		);

		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $changes, $args ) {
				$plan = self::plan_items( $order, $changes, $args['approve'] );

				if ( is_wp_error( $plan ) ) {
					return $plan;
				}

				foreach ( array( 'refund', 'charge' ) as $key ) {
					$expected = $args[ 'expect_' . $key ];

					if ( null !== $expected && abs( (float) $expected - (float) $plan[ $key ] ) > 0.01 ) {
						return new WP_Error( 'wpdevart_ceo_changed', __( 'Prices or stock changed in the meantime. Please check the change again.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
					}
				}

				$result = array(
					'summary' => $plan['summary'],
					'refund'  => 0.0,
					'manual'  => false,
					'child'   => null,
					'pay_url' => '',
					'actor'   => $args['actor'],
				);

				// Something changes right now (the summary counts it once: a change
				// that only waits for its payment is counted when it is paid).
				$changes_now   = $plan['unpaid'] || $plan['refund_lines'] || $plan['immediate_swaps'];
				$result['now'] = (bool) $changes_now;

				if ( $plan['unpaid'] ) {
					self::apply_in_place( $order, $plan );
				} else {
					// 1. More units and dearer options: the customer pays a
					// difference order. It is made first, so nothing changes when
					// it cannot be made or would not cost what was confirmed.
					if ( $plan['adds'] || $plan['pending_swaps'] ) {
						$child = WPDEVART_CEO_Money::create_difference_order(
							$order,
							self::add_lines( $order, $plan['adds'] ),
							$plan['fees'],
							array(
								'swaps'   => $plan['pending_swaps'],
								'adds'    => $plan['adds'],
								'summary' => $plan['summary'],
								'actor'   => $args['actor'],
								'counted' => (bool) $changes_now,
							),
							$plan['charge']
						);

						if ( is_wp_error( $child ) ) {
							return $child;
						}

						$result['child']   = $child;
						$result['pay_url'] = $child->get_checkout_payment_url();
					}

					// 2. Refund fewer units and cheaper options (restocks the units).
					if ( $plan['refund_lines'] ) {
						$refund           = WPDEVART_CEO_Money::refund( $order, $plan['refund_lines'], __( 'Items changed', 'wpdevart-cancel-edit-orders-for-woocommerce' ), true );
						$result['refund'] = $refund['refund'] ? (float) $refund['amount'] : 0.0;
						$result['manual'] = $refund['manual'];

						if ( ! $refund['refund'] ) {
							if ( $result['child'] ) {
								$result['child']->update_status( 'cancelled', __( 'The change could not be made: its refund failed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
							}

							return new WP_Error( 'wpdevart_ceo_refund', '' !== $refund['error'] ? $refund['error'] : __( 'The refund could not be made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
						}
					}

					// 3. Options at the same or a lower price change now.
					foreach ( $plan['immediate_swaps'] as $item_id => $variation_id ) {
						$item = $order->get_item( $item_id );
						$new  = wc_get_product( $variation_id );

						if ( $item instanceof WC_Order_Item_Product && $new instanceof WC_Product_Variation ) {
							self::repoint_item( $order, $item, $new );
						}
					}
				}

				$order = WPDEVART_CEO_Order::get( $order->get_id() );

				WPDEVART_CEO_Order::note(
					$order,
					/* translators: 1: who changed the order, 2: list of changes. */
					sprintf( __( 'Order changed %1$s: %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::actor_label( $args['actor'] ), implode( '; ', $plan['summary'] ) ) . ( $result['refund'] > 0 ? ' ' . sprintf( /* translators: %s: amount. */ __( 'Refunded: %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::money( $order, $result['refund'] ) ) : '' ) . ( $result['child'] ? ' ' . sprintf( /* translators: 1: amount, 2: difference order number. */ __( 'To pay: %1$s (order #%2$s).', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::money( $order, $result['child']->get_total() ), $result['child']->get_order_number() ) : '' ),
					implode( '; ', $plan['summary'] )
				);

				self::record(
					$order,
					$args['actor'],
					array(
						'changed'         => $changes_now ? 1 : 0,
						'items_cancelled' => $plan['cancelled_items'],
						'refunded'        => $result['refund'],
					)
				);

				/**
				 * Fires after items of an order were changed (the parts that apply at
				 * once; a difference order may still wait for payment).
				 *
				 * @param WC_Order $order  Order.
				 * @param array    $result summary, refund, manual, child, pay_url, now (false when the whole change waits for the difference to be paid).
				 * @param array    $plan   The plan.
				 */
				do_action( 'wpdevart_ceo_items_changed', $order, $result, $plan );

				return $result;
			}
		);
	}

	/**
	 * Change the items of an order no money was taken for yet: in place, with
	 * the totals worked out again (the amount to pay, or to collect on
	 * delivery, follows).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 */
	private static function apply_in_place( WC_Order $order, array $plan ) {
		$stock_reduced = (bool) $order->get_data_store()->get_stock_reduced( $order->get_id() );

		if ( ! function_exists( 'wc_maybe_adjust_line_item_product_stock' ) ) {
			include_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		}

		// The order's own item objects (get_item() loads fresh copies, which
		// calculate_totals() would not see).
		$items = $order->get_items( 'line_item' );

		foreach ( $plan['changes'] as $item_id => $change ) {
			$item = isset( $items[ $item_id ] ) ? $items[ $item_id ] : null;

			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$old_qty = max( 1, (int) $item->get_quantity() );

			if ( 'swap' === $change['type'] ) {
				$new = wc_get_product( $change['variation_id'] );

				if ( $new instanceof WC_Product_Variation ) {
					// The difference comes from what the line costs (swap_amount()),
					// so the line never goes below 0; a cheaper option takes the
					// line's coupon share off the price before coupons too.
					$diff     = (float) $change['diff'];
					$total    = (float) $item->get_total();
					$subtotal = (float) $item->get_subtotal();
					$share    = $subtotal > 0 ? max( 0, min( 1, $total / $subtotal ) ) : 1;
					$total    = max( 0, $total + $diff );
					$subtotal = max( $total, $subtotal + ( $diff < 0 && $share > 0 ? $diff / $share : $diff ) );

					self::repoint_item( $order, $item, $new );
					$item->set_subtotal( wc_format_decimal( $subtotal ) );
					$item->set_total( wc_format_decimal( $total ) );
					$item->save();
				}

				continue;
			}

			if ( 'remove' === $change['type'] ) {
				if ( $stock_reduced ) {
					$reduced = (int) $item->get_meta( '_reduced_stock' );
					$product = $item->get_product();

					if ( $reduced > 0 && $product && $product->managing_stock() ) {
						wc_update_product_stock( $product, $reduced, 'increase' );
					}
				}

				$order->remove_item( $item_id );
				continue;
			}

			$new_qty  = (int) $change['qty'];
			$subtotal = (float) $item->get_subtotal();
			$total    = (float) $item->get_total();

			if ( 'decrease' === $change['type'] ) {
				$subtotal = $subtotal / $old_qty * $new_qty;
				$total    = $total / $old_qty * $new_qty;
			} else {
				$extra     = (float) $change['unit'] * ( $new_qty - $old_qty );
				$subtotal += $extra;
				$total    += $extra;
			}

			$item->set_quantity( $new_qty );
			$item->set_subtotal( wc_format_decimal( $subtotal ) );
			$item->set_total( wc_format_decimal( $total ) );
			$item->save();

			if ( $stock_reduced ) {
				wc_maybe_adjust_line_item_product_stock( $item );
			}
		}

		$order->calculate_totals( wc_tax_enabled() );
		$order->save();
	}

	/**
	 * Point an order line at another option of the same product (or, since
	 * API level 2, at another product), keeping what was paid for it, and
	 * move the stock.
	 *
	 * @param WC_Order              $order Order.
	 * @param WC_Order_Item_Product $item  Line.
	 * @param WC_Product            $new   New option or product.
	 */
	public static function repoint_item( WC_Order $order, WC_Order_Item_Product $item, WC_Product $new ) {
		$old = $item->get_product();

		// Units still taken from stock: WooCommerce keeps _reduced_stock net
		// (a restocking refund lowers it by the units it put back).
		$reduced = (int) $item->get_meta( '_reduced_stock' );

		if ( $reduced > 0 ) {
			if ( $old instanceof WC_Product && $old->managing_stock() ) {
				wc_update_product_stock( $old, $reduced, 'increase' );
			}

			if ( $new->managing_stock() ) {
				wc_update_product_stock( $new, $reduced, 'decrease' );
			} else {
				$item->delete_meta_data( '_reduced_stock' );
				$item->delete_meta_data( '_restock_refunded_items' );
			}
		} elseif ( $new->managing_stock() && $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) {
			// The old option kept no stock: take the units left from the new
			// one, as WooCommerce would have at checkout (cancelling puts them
			// back). Refunded units are marked as restocked, so WooCommerce's
			// own stock adjustments count them out.
			$left     = WPDEVART_CEO_Money::qty_left( $order, $item );
			$refunded = (int) $item->get_quantity() - $left;

			if ( $left > 0 ) {
				wc_update_product_stock( $new, $left, 'decrease' );
				$item->update_meta_data( '_reduced_stock', $left );

				if ( $refunded > 0 ) {
					$item->update_meta_data( '_restock_refunded_items', $refunded );
				}
			}
		}

		if ( $old instanceof WC_Product_Variation ) {
			foreach ( array_keys( $old->get_variation_attributes( false ) ) as $key ) {
				$item->delete_meta_data( $key );
			}
		}

		if ( $new instanceof WC_Product_Variation ) {
			foreach ( $new->get_variation_attributes( false ) as $key => $value ) {
				$item->add_meta_data( $key, $value, true );
			}

			$item->set_product_id( $new->get_parent_id() );
			$item->set_variation_id( $new->get_id() );
		} else {
			$item->set_product_id( $new->get_id() );
			$item->set_variation_id( 0 );
		}

		$item->set_name( $new->get_name() );
		$item->save();

		/**
		 * Fires after an order line was moved to another option.
		 *
		 * @param WC_Order_Item_Product $item  Line.
		 * @param WC_Product|null       $old   Previous product.
		 * @param WC_Product            $new   New option (or product).
		 * @param WC_Order              $order Order.
		 */
		do_action( 'wpdevart_ceo_item_repointed', $item, $old, $new, $order );
	}

	/**
	 * A difference order was paid: make the change it paid for.
	 *
	 * @param WC_Order $parent  Changed order.
	 * @param WC_Order $child   Paid difference order.
	 * @param array    $pending swaps (item id => variation id), adds (item id => units), summary.
	 * @return true|WP_Error WP_Error when the order was busy (the caller retries), or wpdevart_ceo_too_late when the order can no longer take the change (the caller refunds it).
	 */
	public static function apply_paid_change( WC_Order $parent, WC_Order $child, array $pending ) {
		return self::locked(
			$parent,
			function ( WC_Order $parent ) use ( $child, $pending ) {
				// Shipped, cancelled, or its time to change ended before the
				// payment: the lines and the stock stay as they are.
				if ( ! self::takes_paid_change( $parent, $child ) ) {
					return new WP_Error( 'wpdevart_ceo_too_late', __( 'The order can no longer be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$done = array();

				foreach ( isset( $pending['swaps'] ) ? (array) $pending['swaps'] : array() as $item_id => $variation_id ) {
					$item = $parent->get_item( (int) $item_id );
					$new  = wc_get_product( (int) $variation_id );

					if ( $item instanceof WC_Order_Item_Product && $new instanceof WC_Product_Variation && WPDEVART_CEO_Money::qty_left( $parent, $item ) > 0 ) {
						self::repoint_item( $parent, $item, $new );
						/* translators: 1: product name, 2: new option such as "Size: L". */
						$done[] = sprintf( __( '%1$s: changed to %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $item->get_name(), wc_get_formatted_variation( $new, true, false, false ) );
					}
				}

				foreach ( isset( $pending['adds'] ) ? (array) $pending['adds'] : array() as $item_id => $add ) {
					$item = $parent->get_item( (int) $item_id );

					if ( $item instanceof WC_Order_Item_Product ) {
						/* translators: 1: number of units, 2: product name, 3: difference order number. */
						$done[] = sprintf( __( '%1$s more × %2$s (on order #%3$s)', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( (int) $add ), $item->get_name(), $child->get_order_number() );
					}
				}

				$items_on_child = count( $child->get_items( 'line_item' ) ) > 0;

				/**
				 * Make an add-on's part of a paid change (a new address, new
				 * products...) and add what changed to the list.
				 *
				 * @since API level 2.
				 *
				 * @param string[] $done    What changed.
				 * @param WC_Order $parent  Changed order (locked).
				 * @param WC_Order $child   Paid difference order.
				 * @param array    $pending The change it paid for.
				 */
				$done = array_values( (array) apply_filters( 'wpdevart_ceo_apply_paid_change', $done, $parent, $child, $pending ) );
				$parent = WPDEVART_CEO_Order::get( $parent->get_id() );

				WPDEVART_CEO_Order::note(
					$parent,
					$items_on_child
						/* translators: 1: difference order number, 2: amount paid, 3: list of changes. */
						? sprintf( __( 'Difference order #%1$s paid (%2$s): %3$s. Ship its items together with this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number(), self::money( $parent, $child->get_total() ), implode( '; ', $done ) )
						/* translators: 1: difference order number, 2: amount paid, 3: list of changes. */
						: sprintf( __( 'Difference order #%1$s paid (%2$s): %3$s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number(), self::money( $parent, $child->get_total() ), implode( '; ', $done ) ),
					implode( '; ', $done )
				);

				// Counted here only when nothing changed at confirmation.
				self::record( $parent, 'system', array( 'changed' => empty( $pending['counted'] ) ? 1 : 0 ) );

				/**
				 * Fires after the change paid by a difference order was made.
				 *
				 * @param WC_Order $parent Changed order.
				 * @param WC_Order $child  Difference order.
				 * @param string[] $done   What changed.
				 */
				do_action( 'wpdevart_ceo_paid_change_applied', $parent, $child, $done );

				return true;
			}
		);
	}

	/* Addresses -------------------------------------------------------------- */

	/**
	 * Address fields customers may change (never the billing email).
	 *
	 * @param string $type shipping|billing.
	 * @return string[]
	 */
	public static function address_keys( $type ) {
		return array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' );
	}

	/**
	 * Validate and plan an address change: at once when shipping and tax stay
	 * the same, otherwise as a request.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $type   shipping|billing.
	 * @param array    $fields Posted fields (unslashed).
	 * @param bool     $approve Whether the store makes the change.
	 * @return array|WP_Error Plan: type, fields (clean), old, changed (labels), request (bool).
	 */
	public static function plan_address( WC_Order $order, $type, array $fields, $approve = false ) {
		$type  = 'billing' === $type ? 'billing' : 'shipping';
		$state = WPDEVART_CEO_Window::state( $order );

		if ( ! $approve && ( 'open' !== $state['state'] || ! $state[ 'can_edit_' . $type ] ) ) {
			return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
		}

		$old   = (array) $order->get_address( $type );
		$clean = array();

		foreach ( self::address_keys( $type ) as $key ) {
			$clean[ $key ] = isset( $fields[ $key ] ) && is_scalar( $fields[ $key ] ) ? trim( sanitize_text_field( (string) $fields[ $key ] ) ) : ( isset( $old[ $key ] ) ? (string) $old[ $key ] : '' );
		}

		$clean['country'] = strtoupper( $clean['country'] );
		$countries        = 'shipping' === $type ? WC()->countries->get_shipping_countries() : WC()->countries->get_allowed_countries();

		if ( ! isset( $countries[ $clean['country'] ] ) ) {
			return new WP_Error( 'wpdevart_ceo_country', __( 'We do not ship to that country.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		$states = WC()->countries->get_states( $clean['country'] );

		if ( is_array( $states ) && $states ) {
			$clean['state'] = strtoupper( $clean['state'] );

			if ( '' !== $clean['state'] && ! isset( $states[ $clean['state'] ] ) ) {
				// Accept the state's name as typed.
				$match = array_search( strtolower( $clean['state'] ), array_map( 'strtolower', $states ), true );

				if ( false === $match ) {
					return new WP_Error( 'wpdevart_ceo_state', __( 'Please choose a valid state or county.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$clean['state'] = $match;
			}
		}

		$locale = WC()->countries->get_address_fields( $clean['country'], $type . '_' );

		foreach ( $locale as $key => $field ) {
			$short = substr( $key, strlen( $type ) + 1 );

			if ( ! empty( $field['required'] ) && isset( $clean[ $short ] ) && '' === $clean[ $short ] && 'email' !== $short ) {
				/* translators: %s: field label. */
				return new WP_Error( 'wpdevart_ceo_required', sprintf( __( '%s is required.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), isset( $field['label'] ) ? wp_strip_all_tags( $field['label'] ) : $short ) );
			}
		}

		if ( '' !== $clean['postcode'] ) {
			$clean['postcode'] = wc_format_postcode( $clean['postcode'], $clean['country'] );

			if ( ! WC_Validation::is_postcode( $clean['postcode'], $clean['country'] ) ) {
				return new WP_Error( 'wpdevart_ceo_postcode', __( 'Please enter a valid postcode / ZIP.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			}
		}

		if ( '' !== $clean['phone'] && ! WC_Validation::is_phone( $clean['phone'] ) ) {
			return new WP_Error( 'wpdevart_ceo_phone', __( 'Please enter a valid phone number.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		/**
		 * Filter a validated address change; return a WP_Error to refuse it
		 * (Premium adds stricter checks here).
		 *
		 * @param array|WP_Error $clean Fields.
		 * @param WC_Order       $order Order.
		 * @param string         $type  shipping|billing.
		 */
		$clean = apply_filters( 'wpdevart_ceo_validate_address', $clean, $order, $type );

		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$changed = array();

		foreach ( $clean as $key => $value ) {
			if ( (string) $value !== ( isset( $old[ $key ] ) ? (string) $old[ $key ] : '' ) ) {
				$changed[] = $key;
			}
		}

		if ( ! $changed ) {
			return new WP_Error( 'wpdevart_ceo_nothing', __( 'Nothing was changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		$request = ! self::same_shipping_and_tax( $order, $type, $old, $clean );

		/**
		 * Filter whether an address change needs the store's approval (it changes
		 * the shipping cost or the tax). Premium re-rates instead.
		 *
		 * @param bool     $request Whether the change becomes a request.
		 * @param WC_Order $order   Order.
		 * @param string   $type    shipping|billing.
		 * @param array    $clean   New fields.
		 * @param array    $old     Old fields.
		 */
		$request = (bool) apply_filters( 'wpdevart_ceo_address_needs_request', $request, $order, $type, $clean, $old );

		return array(
			'type'    => $type,
			'fields'  => $clean,
			'old'     => $old,
			'changed' => $changed,
			'request' => $request,
		);
	}

	/**
	 * Whether an address change keeps the same shipping zone and tax rates.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  shipping|billing.
	 * @param array    $old   Old address.
	 * @param array    $new   New address.
	 * @return bool
	 */
	private static function same_shipping_and_tax( WC_Order $order, $type, array $old, array $new ) {
		$moved = function ( $a, $b ) {
			foreach ( array( 'country', 'state', 'postcode', 'city' ) as $key ) {
				if ( strtoupper( (string) ( isset( $a[ $key ] ) ? $a[ $key ] : '' ) ) !== strtoupper( (string) ( isset( $b[ $key ] ) ? $b[ $key ] : '' ) ) ) {
					return true;
				}
			}

			return false;
		};

		if ( ! $moved( $old, $new ) ) {
			return true; // Street, name or phone only.
		}

		// Shipping zone.
		if ( 'shipping' === $type && $order->get_shipping_methods() && ! $order->has_shipping_method( 'local_pickup' ) ) {
			$zone = function ( $address ) {
				return WC_Shipping_Zones::get_zone_matching_package(
					array(
						'destination' => array(
							'country'  => isset( $address['country'] ) ? $address['country'] : '',
							'state'    => isset( $address['state'] ) ? $address['state'] : '',
							'postcode' => isset( $address['postcode'] ) ? $address['postcode'] : '',
							'city'     => isset( $address['city'] ) ? $address['city'] : '',
						),
					)
				)->get_id();
			};

			if ( $zone( $old ) !== $zone( $new ) ) {
				return false;
			}
		}

		// Tax rates.
		if ( wc_tax_enabled() ) {
			$based_on = get_option( 'woocommerce_tax_based_on', 'shipping' );
			$affects  = ( 'shipping' === $based_on && ( 'shipping' === $type || ! $order->needs_shipping_address() ) ) || ( 'billing' === $based_on && 'billing' === $type );

			if ( $affects ) {
				$classes = array( '' );

				foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
					$classes[] = (string) $item->get_tax_class();
				}

				foreach ( array_unique( $classes ) as $class ) {
					$rates = function ( $address ) use ( $class ) {
						return array_keys(
							WC_Tax::find_rates(
								array(
									'country'   => isset( $address['country'] ) ? $address['country'] : '',
									'state'     => isset( $address['state'] ) ? $address['state'] : '',
									'postcode'  => isset( $address['postcode'] ) ? $address['postcode'] : '',
									'city'      => isset( $address['city'] ) ? $address['city'] : '',
									'tax_class' => 'standard' === $class ? '' : $class,
								)
							)
						);
					};

					if ( $rates( $old ) !== $rates( $new ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Change an address: at once, or as a request when the shipping cost or
	 * tax would change.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $type   shipping|billing.
	 * @param array    $fields Posted fields.
	 * @param array    $args   actor, approve.
	 * @return array|WP_Error result: done (changed|requested), changed (keys).
	 */
	public static function change_address( WC_Order $order, $type, array $fields, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'actor'   => 'customer',
				'approve' => false,
			)
		);

		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $type, $fields, $args ) {
				$plan = self::plan_address( $order, $type, $fields, $args['approve'] );

				if ( is_wp_error( $plan ) ) {
					return $plan;
				}

				if ( $plan['request'] && ! $args['approve'] ) {
					// A request status counts as paid: an order still waiting for
					// its payment (pending, failed, bank transfer on hold) could no
					// longer be paid and would count as revenue, and a payment the
					// gateway is still collecting is recorded only while the order
					// stays on hold (see create_request()). An authorised-only card
					// payment is captured by the store later, so it can wait.
					if ( WPDEVART_CEO_Order::is_unpaid( $order ) && ! $order->is_paid() ) {
						return new WP_Error( 'wpdevart_ceo_contact', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
					}

					return self::create_request(
						$order,
						'change',
						array(
							'address_type' => $plan['type'],
							'fields'       => $plan['fields'],
							'old'          => $plan['old'],
						),
						$args['actor']
					);
				}

				/**
				 * Settle the money of an address change before it is made (the
				 * premium add-on charges or refunds new shipping and tax).
				 * Return a WP_Error to refuse it, an array with "pending" true
				 * when the change waits for a payment (the address is not
				 * written now; add child and pay_url), an array of extra result
				 * keys (refund, manual, by_hand = the part of a manual refund
				 * paid back by hand...) to write it now, or null.
				 *
				 * @since API level 2.
				 *
				 * @param array|WP_Error|null $settled Null.
				 * @param WC_Order            $order   Order.
				 * @param array               $plan    Address plan (type, fields, old, changed, request).
				 * @param array               $args    actor, approve and the caller's own keys.
				 */
				$settled = apply_filters( 'wpdevart_ceo_address_settle', null, $order, $plan, $args );

				if ( is_wp_error( $settled ) ) {
					return $settled;
				}

				if ( is_array( $settled ) && ! empty( $settled['pending'] ) ) {
					return array_merge(
						$settled,
						array(
							'done'    => 'pending',
							'changed' => $plan['changed'],
						)
					);
				}

				// What the add-on settled (a refund...) goes with the plan, so
				// the "Order changed" email can name it.
				if ( is_array( $settled ) && $settled ) {
					$plan['settled'] = $settled;
				}

				self::write_address( WPDEVART_CEO_Order::get( $order->get_id() ), $plan, $args['actor'] );

				return array_merge(
					is_array( $settled ) ? $settled : array(),
					array(
						'done'    => 'changed',
						'changed' => $plan['changed'],
					)
				);
			}
		);
	}

	/**
	 * Store an address change with notes.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Address plan (type, fields, old, changed; settled: what the add-on settled, see wpdevart_ceo_address_settle).
	 * @param string   $actor customer|admin|system.
	 */
	private static function write_address( WC_Order $order, array $plan, $actor ) {
		$type = $plan['type'];

		foreach ( $plan['fields'] as $key => $value ) {
			$setter = 'set_' . $type . '_' . $key;

			if ( is_callable( array( $order, $setter ) ) ) {
				$order->{$setter}( $value );
			}
		}

		$order->save();

		$label = 'billing' === $type ? __( 'Billing address', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Shipping address', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$old   = WC()->countries->get_formatted_address( $plan['old'], ', ' );
		$new   = WC()->countries->get_formatted_address( $plan['fields'], ', ' );

		WPDEVART_CEO_Order::note(
			$order,
			/* translators: 1: "Shipping address" or "Billing address", 2: who changed it, 3: old address, 4: new address. */
			sprintf( __( '%1$s changed %2$s. Before: %3$s. Now: %4$s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $label, self::actor_label( $actor ), $old, $new ),
			/* translators: 1: "Shipping address" or "Billing address", 2: new address. */
			sprintf( __( '%1$s changed to: %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $label, $new )
		);

		self::record( $order, $actor, array( 'changed' => 1 ) );

		/**
		 * Fires after an address of an order was changed.
		 *
		 * @param WC_Order $order Order.
		 * @param array    $plan  type, fields, old, changed; settled (since API level 2: what an add-on settled with the change, such as refund, manual, summary).
		 * @param string   $actor customer|admin|system.
		 */
		do_action( 'wpdevart_ceo_address_changed', $order, $plan, $actor );
	}

	/* Note and "All good" ---------------------------------------------------- */

	/**
	 * Change the order note.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  New note (unslashed).
	 * @param string   $actor customer|admin.
	 * @return array|WP_Error
	 */
	public static function change_note( WC_Order $order, $note, $actor = 'customer' ) {
		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $note, $actor ) {
				$state = WPDEVART_CEO_Window::state( $order );

				if ( 'open' !== $state['state'] || ! $state['can_edit_note'] ) {
					return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
				}

				$note = mb_substr( sanitize_textarea_field( (string) $note ), 0, 1000 );

				if ( $note === $order->get_customer_note() ) {
					return new WP_Error( 'wpdevart_ceo_nothing', __( 'Nothing was changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				$order->set_customer_note( $note );
				$order->save();

				WPDEVART_CEO_Order::note(
					$order,
					/* translators: 1: who changed it, 2: new note. */
					sprintf( __( 'Order note changed %1$s: "%2$s"', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::actor_label( $actor ), $note )
				);

				self::record( $order, $actor, array( 'changed' => 1 ) );

				/**
				 * Fires after the order note was changed.
				 *
				 * @param WC_Order $order Order.
				 * @param string   $note  New note.
				 * @param string   $actor customer|admin.
				 */
				do_action( 'wpdevart_ceo_note_changed', $order, $note, $actor );

				return array( 'done' => 'changed' );
			}
		);
	}

	/**
	 * "All good": the customer confirms nothing needs changing; the window
	 * closes and a held order moves on to Processing.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $actor customer|admin.
	 * @return array|WP_Error
	 */
	public static function all_good( WC_Order $order, $actor = 'customer' ) {
		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $actor ) {
				$state = WPDEVART_CEO_Window::state( $order );

				if ( 'customer' === $actor && ( 'open' !== $state['state'] || ! $state['can_all_good'] ) ) {
					return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
				}

				$order->update_meta_data( WPDEVART_CEO_Order::META_CLOSED, time() );
				$order->save_meta_data();

				// A change still waiting for its payment is dropped with the
				// time to change (the order is packed as it is).
				self::cancel_unpaid_children( $order, __( 'Changes to the order were closed before it was paid.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

				if ( ! WPDEVART_CEO_Hold::release( $order, 'customer' === $actor ? 'all_good' : 'admin' ) ) {
					$order->add_order_note(
						'customer' === $actor
							? __( 'The customer confirmed that nothing needs changing: changes are closed.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
							/* translators: %s: who closed the changes. */
							: sprintf( __( 'Changes closed %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::actor_label( $actor ) )
					);
				}

				return array( 'done' => 'closed' );
			}
		);
	}

	/* Requests --------------------------------------------------------------- */

	/**
	 * The order's request, if it is still open: the order must still wait in
	 * a request status. A request left behind after the store moved the order
	 * on by hand is removed, so it can never be approved or withdrawn (which
	 * would refund again, or move a cancelled or shipped order back).
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error The request.
	 */
	private static function open_request( WC_Order $order ) {
		$request = WPDEVART_CEO_Order::get_request( $order );

		if ( ! $request ) {
			return new WP_Error( 'wpdevart_ceo_no_request', __( 'This order has no open request.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		if ( ! WPDEVART_CEO_Order::has_request_status( $order ) ) {
			$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
			$order->save_meta_data();
			WPDEVART_CEO_Window::flush( $order->get_id() );

			return new WP_Error( 'wpdevart_ceo_request_closed', __( 'This request is no longer open: the order status was changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		return $request;
	}

	/**
	 * Turn a cancellation or change into a request the store approves.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  cancel|change.
	 * @param array    $data  Request data (reason, comment / address_type, fields, old).
	 * @param string   $actor customer|admin.
	 * @return array|WP_Error result: done (requested).
	 */
	private static function create_request( WC_Order $order, $type, array $data, $actor ) {
		// Gateways record a payment they are still collecting (a bank debit
		// clearing, a card payment in a fraud review) only while the order is
		// on hold or waiting for payment: a request status would lose it.
		if ( ! $order->is_paid() && WPDEVART_CEO_Order::payment_in_progress( $order ) && ! WPDEVART_CEO_Money::is_authorized_only( $order ) ) {
			return new WP_Error( 'wpdevart_ceo_contact', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
		}

		$request = array(
			'type'          => 'cancel' === $type ? 'cancel' : 'change',
			'status_before' => $order->get_status(),
			'created'       => time(),
			'by'            => $actor,
			'data'          => $data,
		);

		$order->update_meta_data( WPDEVART_CEO_Order::META_REQUEST, $request );
		$order->save_meta_data();

		if ( 'cancel' === $request['type'] ) {
			$note = __( 'The customer asked to cancel the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			if ( ! empty( $data['reason'] ) ) {
				/* translators: %s: reason. */
				$note .= ' ' . sprintf( __( 'Reason: %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $data['reason'] );
			}

			if ( ! empty( $data['comment'] ) ) {
				/* translators: %s: customer's comment. */
				$note .= ' ' . sprintf( __( 'Comment: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $data['comment'] );
			}
		} elseif ( ! empty( $data['text'] ) ) {
			/* translators: %s: the customer's request, in their words. */
			$note = sprintf( __( 'The customer asked for a change: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $data['text'] );
		} else {
			$note = sprintf(
				/* translators: %s: new address. */
				__( 'The customer asked to change the address to: %s. It changes the shipping cost or tax, so it waits for your approval (shipping and tax are not recalculated when you approve it).', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				WC()->countries->get_formatted_address( isset( $data['fields'] ) ? (array) $data['fields'] : array(), ', ' )
			);
		}

		$order->update_status( 'cancel' === $request['type'] ? WPDEVART_CEO_Statuses::CANCEL_REQUEST : WPDEVART_CEO_Statuses::CHANGE_REQUEST, $note );

		self::record( $order, $actor, array( 'requests' => 1 ) );

		/**
		 * Fires after a customer request was created.
		 *
		 * @param WC_Order $order   Order (now in a request status).
		 * @param array    $request type, status_before, created, by, data.
		 */
		do_action( 'wpdevart_ceo_request_created', $order, $request );

		return array( 'done' => 'requested' );
	}

	/**
	 * A customer's request, in their own words, for a change the plugin
	 * cannot make by itself (the premium add-on's "Need something else?"
	 * form): a change request the store approves once it made the change on
	 * the order screen (the order moves back and the customer is told), or
	 * declines with a message. The order waits in "Change requested" until
	 * then. A customer cannot send one for an order still waiting for its
	 * payment.
	 *
	 * @since API level 2.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $text  What the customer asks (plain text).
	 * @param string   $actor customer|admin.
	 * @return array|WP_Error result: done (requested).
	 */
	public static function request_other( WC_Order $order, $text, $actor = 'customer' ) {
		$text = trim( sanitize_textarea_field( (string) $text ) );

		if ( '' === $text ) {
			return new WP_Error( 'wpdevart_ceo_request_text', __( 'Please tell us what to change.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $text, $actor ) {
				$state = WPDEVART_CEO_Window::state( $order );

				if ( WPDEVART_CEO_Order::get_request( $order ) ) {
					return new WP_Error( 'wpdevart_ceo_request_open', __( 'This order already has a request waiting for the store.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
				}

				if ( 'customer' === $actor && 'open' !== $state['state'] ) {
					return new WP_Error( 'wpdevart_ceo_closed', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
				}

				// A request status counts as paid: an order still waiting for its
				// payment (pending, failed, bank transfer on hold) could no longer
				// be paid and would count as revenue (as in change_address()).
				if ( 'customer' === $actor && WPDEVART_CEO_Order::is_unpaid( $order ) && ! $order->is_paid() ) {
					return new WP_Error( 'wpdevart_ceo_contact', WPDEVART_CEO_Frontend::message( 'msg_contact', $order ) );
				}

				// "manual": approving it makes no change of its own, it moves the order back.
				return self::create_request(
					$order,
					'change',
					array(
						'manual' => true,
						'text'   => $text,
					),
					$actor
				);
			}
		);
	}

	/**
	 * The store approves the open request of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	public static function approve_request( WC_Order $order ) {
		$request = self::open_request( $order );

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$data = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();

		// A change request the store set by hand on the order screen holds no
		// change: approving it only moves the order back.
		$by_hand = 'cancel' !== $request['type'] && ! empty( $data['manual'] );

		// The customer's personal data was erased: the new address is gone.
		if ( ! $by_hand && 'cancel' !== $request['type'] && ( ! empty( $data['erased'] ) || empty( $data['fields'] ) ) ) {
			return new WP_Error( 'wpdevart_ceo_erased', __( 'The customer\'s personal data was erased, so this address change can no longer be approved. Please decline it.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		if ( 'cancel' === $request['type'] ) {
			$result = self::cancel(
				$order,
				array(
					'reason'  => isset( $data['reason'] ) ? $data['reason'] : '',
					'comment' => isset( $data['comment'] ) ? $data['comment'] : '',
					'actor'   => 'admin',
					'approve' => true,
					'request' => true,
					'by_hand' => ! empty( $data['manual'] ),
				)
			);
		} else {
			$result = self::locked(
				$order,
				function ( WC_Order $order ) use ( $request, $data, $by_hand ) {
					$open = self::open_request( $order );

					if ( is_wp_error( $open ) ) {
						return $open;
					}

					if ( $by_hand ) {
						$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
						$order->update_status( ! empty( $request['status_before'] ) ? (string) $request['status_before'] : 'processing', __( 'Change request approved.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

						return array( 'done' => 'approved' );
					}

					$plan = array(
						'type'    => isset( $data['address_type'] ) && 'billing' === $data['address_type'] ? 'billing' : 'shipping',
						'fields'  => isset( $data['fields'] ) ? (array) $data['fields'] : array(),
						'old'     => isset( $data['old'] ) ? (array) $data['old'] : array(),
						'changed' => array(),
					);

					$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
					$order->update_status( (string) $request['status_before'], __( 'Address change approved.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
					self::write_address( $order, $plan, 'admin' );

					return array( 'done' => 'changed' );
				}
			);
		}

		if ( ! is_wp_error( $result ) ) {
			/**
			 * Fires after the store approved a request.
			 *
			 * @param WC_Order $order   Order.
			 * @param array    $request The request.
			 * @param array    $result  Result of the change.
			 */
			do_action( 'wpdevart_ceo_request_approved', WPDEVART_CEO_Order::get( $order->get_id() ), $request, $result );
		}

		return $result;
	}

	/**
	 * The store declines the open request (or the customer withdraws it):
	 * the order goes back to the status it had.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $message Message to the customer (declines only).
	 * @param string   $actor   admin (decline) | customer (withdraw).
	 * @return array|WP_Error
	 */
	public static function close_request( WC_Order $order, $message = '', $actor = 'admin' ) {
		return self::locked(
			$order,
			function ( WC_Order $order ) use ( $message, $actor ) {
				$request = self::open_request( $order );

				if ( is_wp_error( $request ) ) {
					return $request;
				}

				$message = sanitize_textarea_field( (string) $message );
				$back    = ! empty( $request['status_before'] ) ? (string) $request['status_before'] : 'processing';

				if ( 'customer' === $actor ) {
					$note = __( 'The customer withdrew their request.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				} else {
					/* translators: 1: who declined, 2: message to the customer. */
					$note = sprintf( __( 'Request declined %1$s.%2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), self::actor_label( $actor ), '' !== $message ? ' ' . sprintf( /* translators: %s: message. */ __( 'Message: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $message ) : '' );
				}

				$order->delete_meta_data( WPDEVART_CEO_Order::META_REQUEST );
				$order->update_status( $back, $note );

				/**
				 * Fires after a request was declined by the store or withdrawn by the customer.
				 *
				 * @param WC_Order $order   Order.
				 * @param array    $request The request.
				 * @param string   $message Message to the customer.
				 * @param string   $actor   admin|customer.
				 */
				do_action( 'wpdevart_ceo_request_closed', $order, $request, $message, $actor );

				return array( 'done' => 'customer' === $actor ? 'withdrawn' : 'declined' );
			}
		);
	}
}
