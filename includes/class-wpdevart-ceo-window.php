<?php
/**
 * The eligibility engine: whether an order can still be changed or
 * cancelled, until when, and what each item allows.
 *
 * Everything the storefront shows and every action the plugin performs asks
 * this class first, and asks again at the moment a change is saved.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Change window and permissions (static, no hooks).
 */
class WPDEVART_CEO_Window {

	/**
	 * Per-request cache of computed states, keyed by order id.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Drop the cached state of an order (after it changed).
	 *
	 * @param int $order_id Order id; 0 = all.
	 */
	public static function flush( $order_id = 0 ) {
		if ( $order_id ) {
			unset( self::$cache[ (int) $order_id ] );
		} else {
			self::$cache = array();
		}
	}

	/**
	 * When the window starts: the payment time, or the order time for orders
	 * not paid yet.
	 *
	 * @param WC_Order $order Order.
	 * @return int Timestamp.
	 */
	public static function start( WC_Order $order ) {
		$date = $order->get_date_paid();

		if ( ! $date ) {
			$date = $order->get_date_created();
		}

		return $date ? $date->getTimestamp() : time();
	}

	/**
	 * When the window ends.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  change|cancel.
	 * @return int Timestamp.
	 */
	public static function deadline( WC_Order $order, $kind = 'change' ) {
		$separate = 'cancel' === $kind && ! wpdevart_ceo_is_enabled( 'cancel_same' );
		$key      = $separate ? 'cancel_window' : 'window';
		$extend   = $separate && $order->meta_exists( WPDEVART_CEO_Order::META_EXTEND_CANCEL ) ? WPDEVART_CEO_Order::META_EXTEND_CANCEL : WPDEVART_CEO_Order::META_EXTEND;
		$deadline = self::start( $order ) + wpdevart_ceo_get_duration( $key ) + max( 0, (int) $order->get_meta( $extend ) );

		/**
		 * Filter when an order's change or cancel window ends.
		 *
		 * @param int      $deadline Timestamp.
		 * @param WC_Order $order    Order.
		 * @param string   $kind     change|cancel.
		 */
		return (int) apply_filters( 'wpdevart_ceo_window_deadline', $deadline, $order, $kind );
	}

	/**
	 * Whether the order has shipped, from every signal the plugin knows:
	 * Completed, a tracking number from the main tracking plugins, WooCommerce's
	 * own fulfilment status, or a shipping label.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_shipped( WC_Order $order ) {
		$shipped = $order->has_status( 'completed' );

		if ( ! $shipped ) {
			$fulfilment = (string) $order->get_meta( '_fulfillment_status' );
			$shipped    = '' !== $fulfilment && 'unfulfilled' !== $fulfilment && 'no_fulfillments' !== $fulfilment;
		}

		if ( ! $shipped ) {
			// WooCommerce Shipment Tracking and Advanced Shipment Tracking share
			// the first key; AfterShip writes tracking items and, in its newer
			// fulfilment flow, fulfilments with tracking numbers; WooCommerce
			// Shipping and the older WooCommerce Shipping & Tax store bought
			// labels. Checked against AST 4.0.6, AfterShip 1.18.5, WooCommerce
			// Shipping 2.5.1 and WooCommerce Tax 3.7.6.
			foreach ( array( '_wc_shipment_tracking_items', '_aftership_tracking_items', '_aftership_tracking_number', '_aftership_fulfillments' ) as $key ) {
				$value = $order->get_meta( $key );

				if ( ! empty( $value ) ) {
					$shipped = true;
					break;
				}
			}
		}

		if ( ! $shipped ) {
			$shipped = self::has_label( $order->get_meta( 'wcshipping_labels' ) ) || self::has_label( $order->get_meta( 'wc_connect_labels' ) );
		}

		/**
		 * Filter whether an order has shipped (changes and cancellations stop).
		 *
		 * @param bool     $shipped Whether the order shipped.
		 * @param WC_Order $order   Order.
		 */
		return (bool) apply_filters( 'wpdevart_ceo_order_is_shipped', $shipped, $order );
	}

	/**
	 * Whether WooCommerce Shipping (or WooCommerce Shipping & Tax) holds a
	 * bought label that still counts. Both keep every label they tried: a
	 * label whose purchase failed or that was refunded (voided) does not
	 * count. Labels in an unknown format count, to stay on the safe side.
	 *
	 * @param mixed $labels Label meta (array or JSON).
	 * @return bool
	 */
	private static function has_label( $labels ) {
		if ( empty( $labels ) ) {
			return false;
		}

		if ( is_string( $labels ) ) {
			$labels = json_decode( $labels, true );
		}

		if ( ! is_array( $labels ) ) {
			return true;
		}

		foreach ( $labels as $label ) {
			if ( ! is_array( $label ) || ! isset( $label['status'] ) ) {
				return true;
			}

			$refund = isset( $label['refund'] ) ? (array) $label['refund'] : array();

			if ( 'PURCHASED' === $label['status'] && ( ! $refund || ! isset( $refund['status'] ) || 'complete' !== $refund['status'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Statuses in which customers may change a paid order.
	 *
	 * @return string[] Without wc-.
	 */
	public static function open_statuses() {
		$statuses   = array_map( 'strval', (array) wpdevart_ceo_get_option( 'window_statuses', array( 'processing', 'on-hold' ) ) );
		$statuses[] = WPDEVART_CEO_Statuses::OPEN;

		/**
		 * Filter the order statuses in which customers may change a paid order
		 * (without "wc-").
		 *
		 * @param string[] $statuses Statuses.
		 */
		$statuses = (array) apply_filters( 'wpdevart_ceo_open_statuses', $statuses );

		return array_values( array_unique( array_map( 'strval', $statuses ) ) );
	}

	/**
	 * Product types that are never changed online (their prices and child
	 * items are managed by their own plugins).
	 *
	 * @return string[]
	 */
	public static function locked_types() {
		/**
		 * Filter the product types customers can never swap, change in quantity
		 * or cancel. An order with such an item cannot be cancelled online
		 * either; its address can still be changed.
		 *
		 * @param string[] $types Product types.
		 */
		return (array) apply_filters( 'wpdevart_ceo_locked_product_types', array( 'bundle', 'woosb', 'composite', 'mix-and-match', 'subscription', 'variable-subscription', 'booking', 'accommodation-booking', 'gift-card', 'pw-gift-card', 'giftcard' ) );
	}

	/**
	 * Whether an order line belongs to a product kind whose prices and child
	 * items another plugin manages: a locked product type, a line inside or
	 * holding a bundle, composite or mix-and-match box (WooCommerce Product
	 * Bundles and Composite Products, WPC Product Bundles, Mix and Match),
	 * or a WooCommerce Gift Cards product (a simple or variable product with
	 * the gift card option).
	 *
	 * @param WC_Order_Item_Product $item    Order item.
	 * @param WC_Product            $product Its product.
	 * @return bool
	 */
	private static function is_locked_type( WC_Order_Item_Product $item, WC_Product $product ) {
		if ( in_array( $product->get_type(), self::locked_types(), true ) || self::product_flag( $product, '_gift_card' ) ) {
			return true;
		}

		foreach ( array( '_bundled_by', '_bundled_items', '_composite_parent', '_composite_children', '_woosb_parent_id', '_woosb_ids', '_mnm_container', '_mnm_config' ) as $key ) {
			if ( ! empty( $item->get_meta( $key ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a product (or its parent) is in one of the categories, their
	 * subcategories included.
	 *
	 * @param WC_Product $product Product.
	 * @param int[]      $cats    Category ids.
	 * @return bool
	 */
	private static function in_categories( WC_Product $product, array $cats ) {
		$saved = array_filter( array_map( 'absint', $cats ) );
		$cats  = array();

		foreach ( $saved as $cat ) {
			$cats[] = self::default_language_term( $cat );
		}

		if ( ! $cats ) {
			return false;
		}

		$id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms = wc_get_product_cat_ids( $id );

		foreach ( $terms as $term_id ) {
			if ( in_array( self::default_language_term( $term_id ), $cats, true ) ) {
				return true;
			}

			foreach ( get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				if ( in_array( self::default_language_term( $ancestor ), $cats, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * A product category in the site's default language (WPML, Polylang),
	 * so the categories chosen in the settings also match orders placed in
	 * another language, whose products sit in the translated categories.
	 *
	 * @param int $term_id Category id.
	 * @return int The default-language category id (the id itself without a translation plugin).
	 */
	private static function default_language_term( $term_id ) {
		$term_id = (int) $term_id;

		if ( function_exists( 'pll_get_term' ) && function_exists( 'pll_default_language' ) ) {
			$translated = (int) pll_get_term( $term_id, pll_default_language() );

			return $translated > 0 ? $translated : $term_id;
		}

		$language = apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own API filter.

		if ( $language ) {
			$translated = (int) apply_filters( 'wpml_object_id', $term_id, 'product_cat', true, $language ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own API filter.

			return $translated > 0 ? $translated : $term_id;
		}

		return $term_id;
	}

	/**
	 * A product switch ("no changes" / "no cancellation"), inherited by
	 * variations from their parent.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $key     Meta key.
	 * @return bool
	 */
	private static function product_flag( WC_Product $product, $key ) {
		if ( 'yes' === $product->get_meta( $key ) ) {
			return true;
		}

		if ( $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );

			return $parent instanceof WC_Product && 'yes' === $parent->get_meta( $key );
		}

		return false;
	}

	/**
	 * What one item allows.
	 *
	 * @param WC_Order_Item_Product $item  Order item.
	 * @param WC_Order              $order Order.
	 * @return array swap, qty_up, qty_down, cancel (the order may be cancelled
	 *               with this item in it), cancel_item (the item may be
	 *               cancelled on its own, when the store allows it), locked
	 *               (reason or '').
	 */
	public static function item_rules( WC_Order_Item_Product $item, WC_Order $order ) {
		$product = $item->get_product();
		$rules   = array(
			'swap'        => false,
			'qty_up'      => false,
			'qty_down'    => false,
			'cancel'      => false,
			'cancel_item' => true,
			'locked'      => '',
		);

		$refunded = abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
		$left     = (int) $item->get_quantity() - $refunded;

		if ( $left <= 0 ) {
			$rules['locked'] = 'refunded';
		} elseif ( ! $product instanceof WC_Product ) {
			// The product was deleted: the line can still be refunded when the
			// whole order is cancelled, but not changed on its own.
			$rules['locked']      = 'missing';
			$rules['cancel']      = true;
			$rules['cancel_item'] = false;
		} elseif ( self::is_locked_type( $item, $product ) ) {
			$rules['locked'] = 'type';
		} else {
			$no_change = self::product_flag( $product, '_wpdevart_ceo_no_change' ) || self::in_categories( $product, (array) wpdevart_ceo_get_option( 'no_change_cats', array() ) );
			$no_cancel = self::product_flag( $product, '_wpdevart_ceo_no_cancel' ) || self::in_categories( $product, (array) wpdevart_ceo_get_option( 'no_cancel_cats', array() ) );
			// An order in another currency takes more units only with a rate for it.
			$foreign = $order->get_currency() !== get_woocommerce_currency() && null === WPDEVART_CEO_Money::order_price( $order, 1.0, $product );

			// "No changes": the item keeps its option and its quantity (fewer
			// units or removing it are changes too); the whole order can still
			// be cancelled unless "No cancellation" is also on.
			$rules['cancel']      = ! $no_cancel;
			$rules['cancel_item'] = ! $no_change;
			$rules['qty_down']    = ! $no_cancel && ! $no_change && $left > 1;
			$rules['qty_up']      = ! $no_change && ! $foreign && $product->is_purchasable() && $product->is_in_stock();
			$rules['swap']        = ! $no_change && $product->is_type( 'variation' );

			if ( $no_change && $no_cancel ) {
				$rules['locked'] = 'product';
			}
		}

		/**
		 * Filter what a customer may do with one order item.
		 *
		 * @param array                 $rules swap, qty_up, qty_down, cancel, cancel_item, locked.
		 * @param WC_Order_Item_Product $item  Item.
		 * @param WC_Order              $order Order.
		 */
		return (array) apply_filters( 'wpdevart_ceo_item_rules', $rules, $item, $order );
	}

	/**
	 * Everything the customer can do with an order right now.
	 *
	 * @param WC_Order $order Order.
	 * @return array {
	 *     @type bool   $eligible        Whether the order takes part at all.
	 *     @type string $state           open|closed|request|none.
	 *     @type string $closed_reason   expired|shipped|status|closed_early|''.
	 *     @type bool   $unpaid          Whether no money has been taken yet.
	 *     @type bool   $waiting         Unpaid and waiting for its payment (not cash on delivery): it stays open for cancelling after the window.
	 *     @type int    $deadline        End of the change window (timestamp).
	 *     @type int    $cancel_deadline End of the cancel window (timestamp).
	 *     @type bool   $can_cancel      Whole-order cancellation allowed.
	 *     @type string $cancel_mode     instant|request (what a paid cancellation does).
	 *     @type bool   $can_cancel_items Single items can be cancelled.
	 *     @type bool   $can_edit_shipping, $can_edit_billing, $can_edit_note, $can_edit_items, $can_all_good.
	 *     @type array  $items           Item id => item_rules().
	 *     @type array|null $request     The open request.
	 *     @type int[]  $unpaid_children Ids of difference orders waiting for payment.
	 *     @type int[]  $clearing_children Ids of difference orders whose payment is on its way.
	 * }
	 */
	public static function state( WC_Order $order ) {
		$id = $order->get_id();

		if ( isset( self::$cache[ $id ] ) ) {
			return self::$cache[ $id ];
		}

		$state = array(
			'eligible'          => false,
			'state'             => 'none',
			'closed_reason'     => '',
			'unpaid'            => false,
			'waiting'           => false,
			'deadline'          => 0,
			'cancel_deadline'   => 0,
			'can_cancel'        => false,
			'cancel_mode'       => 'request',
			'can_cancel_items'  => false,
			'can_edit_shipping' => false,
			'can_edit_billing'  => false,
			'can_edit_note'     => false,
			'can_edit_items'    => false,
			'can_all_good'      => false,
			'items'             => array(),
			'request'           => null,
			'unpaid_children'   => array(),
			'clearing_children' => array(),
		);

		if ( WPDEVART_CEO_Order::is_difference_order( $order ) || ! $order->get_id() ) {
			return self::$cache[ $id ] = self::filtered( $state, $order );
		}

		$state['eligible'] = true;
		$state['unpaid']   = WPDEVART_CEO_Order::is_unpaid( $order );

		foreach ( WPDEVART_CEO_Order::unpaid_children( $order ) as $child ) {
			$state['unpaid_children'][] = $child->get_id();
		}

		foreach ( WPDEVART_CEO_Order::clearing_children( $order ) as $child ) {
			$state['clearing_children'][] = $child->get_id();
		}

		// A request is open only while the order waits in a request status: a
		// request left behind after the store moved the order on by hand
		// (cancelled, refunded, completed) no longer counts.
		if ( WPDEVART_CEO_Order::has_request_status( $order ) ) {
			$state['state']   = 'request';
			$state['request'] = WPDEVART_CEO_Order::get_request( $order );

			return self::$cache[ $id ] = self::filtered( $state, $order );
		}

		$state['deadline']        = self::deadline( $order, 'change' );
		$state['cancel_deadline'] = self::deadline( $order, 'cancel' );

		$now          = time();
		$closed_early = (int) $order->get_meta( WPDEVART_CEO_Order::META_CLOSED ) > 0;
		$shipped      = self::is_shipped( $order );

		// Orders not paid yet (other than cash on delivery, which ships
		// unpaid) can be cancelled for as long as they stay unpaid.
		$waiting = $state['unpaid'] && ! WPDEVART_CEO_Order::is_cod( $order ) && $order->has_status( array( 'pending', 'failed', 'on-hold' ) );
		$open    = $order->has_status( self::open_statuses() ) || $waiting;

		$state['waiting'] = $waiting;

		if ( $shipped ) {
			$state['state']         = 'closed';
			$state['closed_reason'] = 'shipped';
		} elseif ( ! $open ) {
			$state['state']         = 'closed';
			$state['closed_reason'] = 'status';
		} elseif ( $closed_early ) {
			$state['state']         = 'closed';
			$state['closed_reason'] = 'closed_early';
		} elseif ( $now >= max( $state['deadline'], $state['cancel_deadline'] ) && ! $waiting ) {
			$state['state']         = 'closed';
			$state['closed_reason'] = 'expired';
		} else {
			$state['state'] = 'open';
		}

		if ( 'open' === $state['state'] ) {
			$change_open = $now < $state['deadline'];
			$cancel_open = $now < $state['cancel_deadline'] || $waiting;
			$locked_type = false;
			$no_cancel   = false;
			$editable    = false;
			$item_cancel = false;
			$subs        = function_exists( 'wcs_order_contains_subscription' ) && ( wcs_order_contains_subscription( $order, 'any' ) || ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) );
			$paid_swaps  = WPDEVART_CEO_Order::paid_swap_items( $order );

			foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}

				$rules = self::item_rules( $item, $order );

				// The store's switches on the Changes and Cancellation tabs.
				if ( ! wpdevart_ceo_is_enabled( 'edit_variation' ) ) {
					$rules['swap'] = false;
				}

				if ( ! wpdevart_ceo_is_enabled( 'edit_quantity' ) ) {
					$rules['qty_up'] = false;
				}

				if ( ! wpdevart_ceo_is_enabled( 'cancel_enabled' ) || ( ! wpdevart_ceo_is_enabled( 'edit_quantity' ) && ! wpdevart_ceo_is_enabled( 'cancel_items' ) ) ) {
					$rules['qty_down'] = false;
				}

				if ( ! wpdevart_ceo_is_enabled( 'cancel_enabled' ) || ! wpdevart_ceo_is_enabled( 'cancel_items' ) ) {
					$rules['cancel_item'] = false;
				} else {
					$rules['cancel_item'] = $rules['cancel'] && ( ! array_key_exists( 'cancel_item', $rules ) || $rules['cancel_item'] );
				}

				if ( ! $change_open || $subs ) {
					$rules['swap']   = false;
					$rules['qty_up'] = false;
				}

				if ( ! $cancel_open || $subs ) {
					$rules['cancel']      = false;
					$rules['cancel_item'] = false;
					$rules['qty_down']    = false;
				}

				// The new option of this line was paid for on a difference order:
				// changing the line again would leave that payment behind (only
				// cancelling the whole order refunds both).
				if ( isset( $paid_swaps[ $item_id ] ) ) {
					$rules['swap']        = false;
					$rules['qty_down']    = false;
					$rules['cancel_item'] = false;
				}

				if ( 'type' === $rules['locked'] ) {
					$locked_type = true;
				}

				if ( ! $rules['cancel'] && 'refunded' !== $rules['locked'] ) {
					$no_cancel = true;
				}

				if ( $rules['swap'] || $rules['qty_up'] || $rules['qty_down'] || $rules['cancel_item'] ) {
					$editable = true;
				}

				if ( $rules['qty_down'] || $rules['cancel_item'] ) {
					$item_cancel = true;
				}

				$state['items'][ $item_id ] = $rules;
			}

			$cancel_on = wpdevart_ceo_is_enabled( 'cancel_enabled' );
			$paid_ok   = ! $state['unpaid'] || WPDEVART_CEO_Order::is_cod( $order ) || wpdevart_ceo_is_enabled( 'cancel_unpaid' );

			$state['can_cancel']        = $cancel_on && $cancel_open && $paid_ok && ! $no_cancel;
			$state['cancel_mode']       = $state['unpaid'] && wpdevart_ceo_is_enabled( 'cancel_unpaid' ) ? 'instant' : ( 'instant' === wpdevart_ceo_get_option( 'cancel_mode' ) ? 'instant' : 'request' );
			$state['can_cancel_items']  = $cancel_on && $cancel_open && wpdevart_ceo_is_enabled( 'cancel_items' ) && ! $locked_type && $item_cancel;
			// Subscriptions copy their own address into every renewal, so an
			// address changed on one order would not last: the customer
			// contacts the store instead.
			$state['can_edit_shipping'] = $change_open && ! $subs && wpdevart_ceo_is_enabled( 'edit_shipping' ) && $order->needs_shipping_address();
			$state['can_edit_billing']  = $change_open && ! $subs && wpdevart_ceo_is_enabled( 'edit_billing' );
			$state['can_edit_note']     = $change_open && wpdevart_ceo_is_enabled( 'edit_note' );
			$state['can_edit_items']    = $editable && ( $change_open || $state['can_cancel_items'] );
			$state['can_all_good']      = $change_open && wpdevart_ceo_is_enabled( 'all_good' ) && ! $state['unpaid'];

			// A change waiting for its difference to be paid (or for that
			// payment to clear) blocks new item changes, so two pay links never
			// compete. A card payment that is only authorised cannot be partly
			// refunded, and a payment the gateway is still collecting keeps its
			// amount: only cancelling the whole order (which releases the
			// authorisation) and addresses.
			if ( $state['unpaid_children'] || $state['clearing_children'] || WPDEVART_CEO_Money::is_authorized_only( $order ) || WPDEVART_CEO_Order::payment_in_progress( $order ) ) {
				$state['can_edit_items']   = false;
				$state['can_cancel_items'] = false;

				foreach ( $state['items'] as $item_id => $rules ) {
					$state['items'][ $item_id ] = array_merge(
						$rules,
						array(
							'swap'        => false,
							'qty_up'      => false,
							'qty_down'    => false,
							'cancel_item' => false,
						)
					);
				}
			}

			// A payment the gateway is still collecting (a bank debit clearing,
			// a card payment in a fraud review) is recorded only while the order
			// stays on hold, and may not be refundable yet: it is not cancelled
			// online (the customer contacts the store). An authorised-only card
			// payment is: cancelling releases it.
			if ( WPDEVART_CEO_Order::payment_in_progress( $order ) && ! WPDEVART_CEO_Money::is_authorized_only( $order ) ) {
				$state['can_cancel'] = false;
			}

			if ( ! $state['can_cancel'] && ! $state['can_cancel_items'] && ! $state['can_edit_shipping'] && ! $state['can_edit_billing'] && ! $state['can_edit_note'] && ! $state['can_edit_items'] ) {
				$state['state']         = 'closed';
				$state['closed_reason'] = 'expired';
			}
		}

		return self::$cache[ $id ] = self::filtered( $state, $order );
	}

	/**
	 * Apply the public filter to a computed state.
	 *
	 * @param array    $state State.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function filtered( array $state, WC_Order $order ) {
		/**
		 * Filter what a customer can do with an order right now.
		 *
		 * @param array    $state See WPDEVART_CEO_Window::state().
		 * @param WC_Order $order Order.
		 */
		$filtered = apply_filters( 'wpdevart_ceo_order_state', $state, $order );

		return is_array( $filtered ) ? $filtered : $state;
	}

	/**
	 * Seconds left in the change window (0 when closed).
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	public static function seconds_left( WC_Order $order ) {
		$state = self::state( $order );

		if ( 'open' !== $state['state'] ) {
			return 0;
		}

		return max( 0, max( $state['deadline'], $state['cancel_deadline'] ) - time() );
	}

	/**
	 * A short, human time span: "47 min", "3 h 10 min", "1 h", "2 days 4 h".
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function human_left( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		$days    = (int) floor( $seconds / DAY_IN_SECONDS );
		$hours   = (int) floor( ( $seconds % DAY_IN_SECONDS ) / HOUR_IN_SECONDS );
		$minutes = (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );

		if ( $days > 0 ) {
			/* translators: 1: number of days, 2: number of hours. */
			return sprintf( _n( '%1$s day %2$s h', '%1$s days %2$s h', $days, 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $days ), number_format_i18n( $hours ) );
		}

		// A whole hour reads "1 h" (never "1 h 1 min" for 60:00).
		if ( $hours > 0 && 0 === $minutes ) {
			/* translators: %s: number of hours. */
			return sprintf( __( '%s h', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $hours ) );
		}

		// Under a minute still reads "1 min", never "0 min".
		$minutes = max( $seconds > 0 ? 1 : 0, $minutes );

		if ( $hours > 0 ) {
			/* translators: 1: number of hours, 2: number of minutes. */
			return sprintf( __( '%1$s h %2$s min', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $hours ), number_format_i18n( $minutes ) );
		}

		/* translators: %s: number of minutes. */
		return sprintf( __( '%s min', 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $minutes ) );
	}
}
