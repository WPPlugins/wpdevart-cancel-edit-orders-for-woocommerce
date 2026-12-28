<?php
/**
 * Order data the plugin keeps: meta keys and small helpers around them.
 * Everything goes through the WooCommerce CRUD, so HPOS and the legacy
 * posts storage behave alike.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order meta helpers (static, no hooks).
 */
class WPDEVART_CEO_Order {

	/**
	 * Time the customer or the store closed the window early ("All good",
	 * "Close now").
	 */
	const META_CLOSED = '_wpdevart_ceo_closed';

	/**
	 * Extra seconds the store gave the customer.
	 */
	const META_EXTEND = '_wpdevart_ceo_extend';

	/**
	 * Extra seconds the store gave the customer to cancel, when the time to
	 * cancel is separate from the time to change (META_EXTEND counts when
	 * it is missing).
	 */
	const META_EXTEND_CANCEL = '_wpdevart_ceo_extend_cancel';

	/**
	 * "yes" once the order entered the "Open for changes" hold (it is
	 * released once).
	 */
	const META_HELD = '_wpdevart_ceo_held';

	/**
	 * The open request: array( type, status_before, created, by, data ).
	 */
	const META_REQUEST = '_wpdevart_ceo_request';

	/**
	 * Ids of linked difference orders (on the parent).
	 */
	const META_CHILDREN = '_wpdevart_ceo_children';

	/**
	 * Id of the parent order (on a difference order).
	 */
	const META_PARENT = '_wpdevart_ceo_parent';

	/**
	 * The change a difference order pays for, applied when it is paid.
	 */
	const META_PENDING = '_wpdevart_ceo_pending_change';

	/**
	 * Amount the store still has to refund by hand.
	 */
	const META_MANUAL_REFUND = '_wpdevart_ceo_manual_refund';

	/**
	 * Time the plugin cancelled the order, kept while it stays Cancelled:
	 * WooCommerce's Cancelled emails may be sent later, in another request
	 * ("Deferred emails"), and still have to know who cancelled it.
	 */
	const META_CANCELLED = '_wpdevart_ceo_cancelled';

	/**
	 * Value of created_via on difference orders.
	 */
	const CREATED_VIA = 'wpdevart-ceo';

	/**
	 * Get an order object.
	 *
	 * @param int|WC_Order $order Order or id.
	 * @return WC_Order|null A shop order (never a refund), or null.
	 */
	public static function get( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = is_numeric( $order ) ? wc_get_order( (int) $order ) : null;
		}

		return $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ? $order : null;
	}

	/**
	 * Whether the order is a difference order the plugin created.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_difference_order( WC_Order $order ) {
		return self::CREATED_VIA === $order->get_created_via() || (int) $order->get_meta( self::META_PARENT ) > 0;
	}

	/**
	 * The open request of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Request: type (cancel|change), status_before, created, by, data.
	 */
	public static function get_request( WC_Order $order ) {
		$request = $order->get_meta( self::META_REQUEST );

		return is_array( $request ) && ! empty( $request['type'] ) ? $request : null;
	}

	/**
	 * Ids of the difference orders linked to an order.
	 *
	 * @param WC_Order $order Parent order.
	 * @return int[]
	 */
	public static function children( WC_Order $order ) {
		$ids = $order->get_meta( self::META_CHILDREN );

		return is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
	}

	/**
	 * Whether a difference order still waits for its money: pending, failed,
	 * or on hold without a payment date (a card payment only authorised,
	 * which cancelling releases). A payment that is already on its way (see
	 * payment_clearing()) does not wait: cancelling would lose it.
	 *
	 * @param WC_Order $child Difference order.
	 * @return bool
	 */
	public static function awaits_payment( WC_Order $child ) {
		return $child->has_status( array( 'pending', 'failed' ) ) || ( $child->has_status( 'on-hold' ) && ! $child->get_date_paid() && ! self::payment_clearing( $child ) );
	}

	/**
	 * Whether the money of a difference order is on its way: on hold with no
	 * payment date while the gateway collects a payment the customer already
	 * made (a bank debit such as SEPA still clearing, a captured card payment
	 * in a fraud review). Such an order is neither expired nor cancelled with
	 * its order: the gateway marks it paid (its change is then made, or the
	 * payment refunded when it is paid after the order's time to change, as
	 * WPDEVART_CEO_Changes::takes_paid_change() judges by the payment date;
	 * the pay page does not offer methods that take days, see
	 * WPDEVART_CEO_Money::DELAYED_METHODS) or failed (it then expires).
	 *
	 * @param WC_Order $child Difference order.
	 * @return bool
	 */
	public static function payment_clearing( WC_Order $child ) {
		return $child->has_status( 'on-hold' ) && ! $child->get_date_paid() && self::payment_in_progress( $child ) && ! WPDEVART_CEO_Money::is_authorized_only( $child );
	}

	/**
	 * Difference orders of an order that still wait for payment.
	 *
	 * @param WC_Order $order Parent order.
	 * @return WC_Order[]
	 */
	public static function unpaid_children( WC_Order $order ) {
		$unpaid = array();

		foreach ( self::children( $order ) as $id ) {
			$child = self::get( $id );

			if ( $child && self::awaits_payment( $child ) ) {
				$unpaid[] = $child;
			}
		}

		return $unpaid;
	}

	/**
	 * Difference orders of an order whose payment is on its way (see
	 * payment_clearing()).
	 *
	 * @param WC_Order $order Parent order.
	 * @return WC_Order[]
	 */
	public static function clearing_children( WC_Order $order ) {
		$clearing = array();

		foreach ( self::children( $order ) as $id ) {
			$child = self::get( $id );

			if ( $child && self::payment_clearing( $child ) ) {
				$clearing[] = $child;
			}
		}

		return $clearing;
	}

	/**
	 * Difference orders of an order whose money was taken and not refunded
	 * yet (cancelling the order refunds them too).
	 *
	 * @param WC_Order $order Parent order.
	 * @return WC_Order[]
	 */
	public static function paid_children( WC_Order $order ) {
		$paid = array();

		foreach ( self::children( $order ) as $id ) {
			$child = self::get( $id );

			if ( $child && ! self::awaits_payment( $child ) && ! $child->has_status( array( 'cancelled', 'refunded', 'failed', 'pending', 'trash', 'checkout-draft' ) ) && ( $child->is_paid() || $child->get_date_paid() ) ) {
				$paid[] = $child;
			}
		}

		return $paid;
	}

	/**
	 * Lines of an order whose new option was paid for on a difference order
	 * (item id => difference order id). Changing such a line again would
	 * leave that payment behind, so only the whole order can still be
	 * cancelled, which refunds both.
	 *
	 * @param WC_Order $order Parent order.
	 * @return int[]
	 */
	public static function paid_swap_items( WC_Order $order ) {
		$items = array();

		foreach ( self::paid_children( $order ) as $child ) {
			$pending = $child->get_meta( self::META_PENDING );

			if ( '' === (string) $child->get_meta( '_wpdevart_ceo_applied' ) || '' !== (string) $child->get_meta( '_wpdevart_ceo_refused' ) || ! is_array( $pending ) ) {
				continue;
			}

			/**
			 * Filter the lines of an order whose new option or product was
			 * paid for on one of its difference orders (the change was made).
			 * Such lines are locked: only more units, or cancelling the whole
			 * order, which refunds both. An add-on adds the lines of its own
			 * paid changes, such as a product swapped for another product.
			 *
			 * @since API level 2.
			 *
			 * @param int[]    $item_ids Item ids of the order (the plugin's own option swaps).
			 * @param array    $pending  The change that was paid on the difference order.
			 * @param WC_Order $child    Difference order (paid, change made).
			 * @param WC_Order $order    Order.
			 */
			$lines = (array) apply_filters( 'wpdevart_ceo_paid_swap_lines', empty( $pending['swaps'] ) ? array() : array_keys( (array) $pending['swaps'] ), $pending, $child, $order );

			foreach ( $lines as $item_id ) {
				if ( absint( $item_id ) ) {
					$items[ absint( $item_id ) ] = (int) $child->get_id();
				}
			}
		}

		return $items;
	}

	/**
	 * Whether the order is in one of the plugin's request statuses.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_request_status( WC_Order $order ) {
		return $order->has_status( array( WPDEVART_CEO_Statuses::CANCEL_REQUEST, WPDEVART_CEO_Statuses::CHANGE_REQUEST ) );
	}

	/**
	 * Whether a payment gateway has authorised, captured or started to
	 * collect the money of an order WooCommerce does not count as paid yet:
	 * a card payment only authorised (Stripe, WooPayments), a captured card
	 * payment held for a fraud review, or a bank debit that is still
	 * clearing. Such orders are never changed in place: the amount the
	 * gateway holds or collects stays the same.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function payment_in_progress( WC_Order $order ) {
		if ( $order->get_date_paid() || ! $order->has_status( array( 'pending', 'on-hold' ) ) || in_array( $order->get_payment_method(), array( 'bacs', 'cheque', 'cod' ), true ) ) {
			return false;
		}

		return '' !== (string) $order->get_transaction_id()
			|| '' !== (string) $order->get_meta( '_stripe_charge_captured' )
			|| in_array( (string) $order->get_meta( '_intention_status' ), array( 'requires_capture', 'processing', 'succeeded' ), true );
	}

	/**
	 * Whether no money has been taken for the order yet: waiting for
	 * payment, an unpaid bank transfer or cheque order, or a cash on delivery
	 * order (paid on delivery). An order whose money a payment gateway holds
	 * or is collecting is not unpaid, even before WooCommerce marks it paid.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_unpaid( WC_Order $order ) {
		if ( $order->has_status( 'failed' ) ) {
			// The payment failed, or its authorisation expired.
			$unpaid = true;
		} elseif ( WPDEVART_CEO_Money::is_authorized_only( $order ) || self::payment_in_progress( $order ) ) {
			$unpaid = false;
		} elseif ( $order->has_status( 'pending' ) ) {
			$unpaid = true;
		} elseif ( 'cod' === $order->get_payment_method() ) {
			$unpaid = ! $order->get_date_paid();
		} else {
			$unpaid = ! $order->is_paid() && ! $order->get_date_paid();
		}

		/**
		 * Filter whether no money has been taken for an order yet (such orders
		 * are changed in place and cancelled without a refund).
		 *
		 * @param bool     $unpaid Whether the order is unpaid.
		 * @param WC_Order $order  Order.
		 */
		return (bool) apply_filters( 'wpdevart_ceo_order_is_unpaid', $unpaid, $order );
	}

	/**
	 * Whether the order is paid by cash on delivery.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_cod( WC_Order $order ) {
		return 'cod' === $order->get_payment_method();
	}

	/**
	 * Add an order note for the store, optionally with a short note the
	 * customer sees on their order.
	 *
	 * The customer note is flagged directly instead of through
	 * add_order_note( ..., 1 ), which would also send WooCommerce's "Customer
	 * note" email: the plugin sends its own email for every change.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $note     Note for the store.
	 * @param string   $customer Short note for the customer ('' = none).
	 */
	public static function note( WC_Order $order, $note, $customer = '' ) {
		$order->add_order_note( $note, 0, false );

		if ( '' !== $customer && wpdevart_ceo_is_enabled( 'customer_notes' ) ) {
			$note_id = $order->add_order_note( $customer, 0, false );

			if ( $note_id ) {
				add_comment_meta( $note_id, 'is_customer_note', 1 );
			}
		}
	}
}
