<?php
/**
 * The money side of every change.
 *
 * Lower totals become real WooCommerce refunds, line by line and tax rate by
 * tax rate, through the payment gateway when it can refund (otherwise the
 * refund is recorded and the order flagged "Manual refund needed"). Higher
 * totals never raise a paid order's total: the customer pays a linked
 * difference order, and the change is applied once it is paid.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Refunds and difference orders.
 */
class WPDEVART_CEO_Money {

	/**
	 * Scheduled action that cancels an unpaid difference order.
	 */
	const EXPIRE_HOOK = 'wpdevart_ceo_expire_difference';

	/**
	 * Scheduled retry of a paid change that found the order busy.
	 */
	const RETRY_HOOK = 'wpdevart_ceo_retry_paid_change';

	/**
	 * Scheduled refund of a difference order paid when its change could no
	 * longer be made (it runs after the payment itself is complete).
	 */
	const REFUSE_HOOK = 'wpdevart_ceo_refuse_paid_change';

	/**
	 * Payment methods that take no money when the customer pays (cash on
	 * delivery, bank transfer, cheque): a difference order never offers them.
	 */
	const OFFLINE_METHODS = array( 'cod', 'bacs', 'cheque' );

	/**
	 * Stripe payment methods whose money arrives days after the customer pays
	 * (bank debits, vouchers paid at a shop, Sofort): a difference order must
	 * be paid within the time to change, so it never offers them. The ids are
	 * Stripe's own ("stripe_" + method).
	 */
	const DELAYED_METHODS = array( 'stripe_sepa_debit', 'stripe_us_bank_account', 'stripe_au_becs_debit', 'stripe_bacs_debit', 'stripe_acss_debit', 'stripe_sofort', 'stripe_boleto', 'stripe_oxxo', 'stripe_multibanco' );

	/**
	 * Whether a refund is being made by the plugin right now and its own email
	 * replaces WooCommerce's "Refunded order" email.
	 *
	 * @var bool
	 */
	private static $refunding = false;

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'woocommerce_create_refund', array( $this, 'mark_refund' ) );
		add_filter( 'woocommerce_email_enabled_customer_refunded_order', array( $this, 'quiet_refund_email' ), 10, 3 );
		// The same email takes this id for a partial refund.
		add_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', array( $this, 'quiet_refund_email' ), 10, 3 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry_paid' ) );
		add_action( self::REFUSE_HOOK, array( __CLASS__, 'refuse_paid' ) );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_unpaid' ), 10, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', array( $this, 'no_customer_cancel' ), 20, 2 );
		add_filter( 'woocommerce_order_needs_payment', array( $this, 'payable_in_time' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'online_gateways_only' ), 50 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_filter( 'woocommerce_email_enabled_customer_processing_order', array( $this, 'no_order_email' ), 10, 2 );
		add_filter( 'woocommerce_email_enabled_customer_completed_order', array( $this, 'no_order_email' ), 10, 2 );
		add_filter( 'woocommerce_email_enabled_customer_on_hold_order', array( $this, 'no_order_email' ), 10, 2 );
		add_action( self::EXPIRE_HOOK, array( __CLASS__, 'expire' ) );
	}

	/* Gateways ------------------------------------------------------------ */

	/**
	 * Whether the order's payment method can refund automatically.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function gateway_can_refund( WC_Order $order ) {
		$gateway = wc_get_payment_gateway_by_order( $order );
		$can     = $gateway instanceof WC_Payment_Gateway && $gateway->supports( 'refunds' ) && $gateway->can_refund_order( $order );

		/**
		 * Filter whether an order's payment can be refunded automatically.
		 *
		 * @param bool     $can   Whether the gateway refunds this order.
		 * @param WC_Order $order Order.
		 */
		return (bool) apply_filters( 'wpdevart_ceo_gateway_can_refund', $can, $order );
	}

	/**
	 * Whether the card payment is only authorised, not captured yet (Stripe
	 * and WooPayments manual capture). Such orders can be cancelled (the
	 * gateway releases the authorisation) but not partly refunded.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_authorized_only( WC_Order $order ) {
		$authorized = 'no' === $order->get_meta( '_stripe_charge_captured' ) || 'requires_capture' === $order->get_meta( '_intention_status' );

		/**
		 * Filter whether an order's payment is authorised but not captured.
		 *
		 * @param bool     $authorized Whether only an authorisation exists.
		 * @param WC_Order $order      Order.
		 */
		return (bool) apply_filters( 'wpdevart_ceo_order_is_authorized_only', $authorized, $order );
	}

	/* Refund amounts ------------------------------------------------------ */

	/**
	 * Round to the store's price decimals.
	 *
	 * @param float $amount Amount.
	 * @return float
	 */
	public static function round( $amount ) {
		return (float) wc_format_decimal( (float) $amount, wc_get_price_decimals() );
	}

	/**
	 * A price of this request (in the shop's current currency) in the
	 * currency the order was paid in: the same amount when they match; for an
	 * order in another currency, what a converter gives (the premium add-on
	 * asks the store's currency plugin), else null, and the change that needs
	 * the price stays closed ("please contact us").
	 *
	 * @since API level 2.
	 *
	 * @param WC_Order        $order   Order.
	 * @param float           $amount  Amount in the current currency.
	 * @param WC_Product|null $product Product the price is of, if any.
	 * @return float|null
	 */
	public static function order_price( WC_Order $order, $amount, $product = null ) {
		$from = get_woocommerce_currency();

		if ( $order->get_currency() === $from ) {
			return (float) $amount;
		}

		/**
		 * Convert an amount into the currency an order was paid in, for a
		 * change that needs a new price (a dearer option, more units, an added
		 * product). Return null when no rate is known.
		 *
		 * @since API level 2.
		 *
		 * @param float|null      $converted Null.
		 * @param float           $amount    Amount (excluding tax) in $from.
		 * @param WC_Order        $order     Order (its currency is the target).
		 * @param WC_Product|null $product   Product the price is of, if any.
		 * @param string          $from      Currency of the amount (the shop's current currency).
		 */
		$converted = apply_filters( 'wpdevart_ceo_price_in_order_currency', null, (float) $amount, $order, $product, $from );

		return is_numeric( $converted ) ? self::round( (float) $converted ) : null;
	}

	/**
	 * Quantity of an item that is not refunded yet.
	 *
	 * @param WC_Order      $order Order.
	 * @param WC_Order_Item $item  Item.
	 * @return int
	 */
	public static function qty_left( WC_Order $order, WC_Order_Item $item ) {
		return (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
	}

	/**
	 * Refund line for $qty units of an item: what is still paid per unit (the
	 * discount included, earlier refunds on the line taken off), tax rate by
	 * tax rate. The last units take whatever is left, so rounding never
	 * leaves cents behind.
	 *
	 * @param WC_Order              $order Order.
	 * @param WC_Order_Item_Product $item  Item.
	 * @param int                   $qty   Units to refund.
	 * @return array qty, refund_total, refund_tax (rate id => amount).
	 */
	public static function unit_refund_line( WC_Order $order, WC_Order_Item_Product $item, $qty ) {
		$qty   = max( 0, (int) $qty );
		$left  = max( 1, self::qty_left( $order, $item ) );
		$last  = $qty >= $left;
		$taxes = $item->get_taxes();
		$paid  = (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() );
		$total = $last ? $paid : $paid / $left * $qty;
		$tax   = array();

		foreach ( isset( $taxes['total'] ) ? (array) $taxes['total'] : array() as $rate_id => $amount ) {
			if ( '' === $amount || null === $amount ) {
				continue;
			}

			$rate_paid       = (float) $amount - (float) $order->get_tax_refunded_for_item( $item->get_id(), $rate_id );
			$tax[ $rate_id ] = self::round( $last ? $rate_paid : $rate_paid / $left * $qty );
		}

		return array(
			'qty'          => $qty,
			'refund_total' => self::round( max( 0, $total ) ),
			'refund_tax'   => $tax,
		);
	}

	/**
	 * Refund line for an amount of an item (a price difference), taxed with
	 * the item's own effective rates, without units.
	 *
	 * @param WC_Order_Item_Product $item   Item.
	 * @param float                 $amount Amount excluding tax.
	 * @return array qty (0), refund_total, refund_tax.
	 */
	public static function amount_refund_line( WC_Order_Item_Product $item, $amount ) {
		$amount = max( 0, (float) $amount );
		$total  = (float) $item->get_total();
		$taxes  = $item->get_taxes();
		$tax    = array();

		foreach ( isset( $taxes['total'] ) ? (array) $taxes['total'] : array() as $rate_id => $rate_amount ) {
			if ( '' === $rate_amount || null === $rate_amount || $total <= 0 ) {
				continue;
			}

			$tax[ $rate_id ] = self::round( $amount * (float) $rate_amount / $total );
		}

		return array(
			'qty'          => 0,
			'refund_total' => self::round( $amount ),
			'refund_tax'   => $tax,
		);
	}

	/**
	 * What moving the units left on a line to another option costs or gives
	 * back, excluding tax, from what is still paid for the line:
	 *
	 * - a cheaper option refunds the price difference, but never more than is
	 *   still paid for the line beyond the new option's price with the line's
	 *   coupon share (an ended sale or a coupon never pays out more than was
	 *   paid);
	 * - a dearer option costs the new price minus the old option's current
	 *   price or what was paid for it before coupons, whichever is higher (an
	 *   ended sale or a coupon never creates a charge, and a new sale on the
	 *   old option does not either).
	 *
	 * @param WC_Order              $order     Order.
	 * @param WC_Order_Item_Product $item      Line.
	 * @param float                 $old_price Old option's current price, excluding tax.
	 * @param float                 $new_price New option's current price, excluding tax.
	 * @return float Amount for all units left: above 0 to pay, below 0 to refund.
	 */
	public static function swap_amount( WC_Order $order, WC_Order_Item_Product $item, $old_price, $new_price ) {
		$left     = max( 1, self::qty_left( $order, $item ) );
		$total    = (float) $item->get_total();
		$subtotal = (float) $item->get_subtotal();
		$paid     = max( 0, $total - (float) $order->get_total_refunded_for_item( $item->get_id() ) ) / $left;
		$share    = $subtotal > 0 ? max( 0, min( 1, $total / $subtotal ) ) : 1;

		if ( $new_price < $old_price ) {
			$unit = max( 0, min( $old_price - $new_price, $paid - $new_price * $share ) );

			return -self::round( $unit * $left );
		}

		$before = $share > 0 ? $paid / $share : $subtotal / max( 1, (int) $item->get_quantity() );
		$unit   = max( 0, $new_price - max( $old_price, $before ) );

		return self::round( $unit * $left );
	}

	/**
	 * Refund lines for everything not refunded yet: products, shipping and
	 * fees.
	 *
	 * @param WC_Order $order Order.
	 * @return array Item id => refund line.
	 */
	public static function full_refund_lines( WC_Order $order ) {
		$lines = array();

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( $item instanceof WC_Order_Item_Product && self::qty_left( $order, $item ) > 0 ) {
				$lines[ $item_id ] = self::unit_refund_line( $order, $item, self::qty_left( $order, $item ) );
			}
		}

		foreach ( $order->get_items( array( 'shipping', 'fee' ) ) as $item_id => $item ) {
			$taxes = $item->get_taxes();
			$tax   = array();

			foreach ( isset( $taxes['total'] ) ? (array) $taxes['total'] : array() as $rate_id => $amount ) {
				if ( '' !== $amount && null !== $amount ) {
					$tax[ $rate_id ] = self::round( (float) $amount - (float) $order->get_tax_refunded_for_item( $item_id, $rate_id, $item->get_type() ) );
				}
			}

			$lines[ $item_id ] = array(
				'qty'          => 0,
				'refund_total' => self::round( (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item_id, $item->get_type() ) ),
				'refund_tax'   => $tax,
			);
		}

		return $lines;
	}

	/**
	 * Sum of refund lines.
	 *
	 * @param array $lines Refund lines.
	 * @return float
	 */
	public static function lines_total( array $lines ) {
		$sum = 0.0;

		foreach ( $lines as $line ) {
			$sum += (float) $line['refund_total'] + array_sum( array_map( 'floatval', (array) $line['refund_tax'] ) );
		}

		return self::round( $sum );
	}

	/**
	 * Scale refund lines down to a total (the order has less left to refund
	 * than its lines add up to, after a refund made without lines). Units
	 * stay; the rounding rest goes on the largest line.
	 *
	 * @param array $lines Refund lines.
	 * @param float $total Total the lines must add up to.
	 * @return array
	 */
	public static function scale_lines( array $lines, $total ) {
		$sum   = self::lines_total( $lines );
		$total = max( 0, (float) $total );

		if ( $sum <= 0 || $total >= $sum ) {
			return $lines;
		}

		$factor  = $total / $sum;
		$largest = null;

		foreach ( $lines as $id => $line ) {
			$lines[ $id ]['refund_total'] = self::round( (float) $line['refund_total'] * $factor );

			foreach ( (array) $line['refund_tax'] as $rate_id => $amount ) {
				$lines[ $id ]['refund_tax'][ $rate_id ] = self::round( (float) $amount * $factor );
			}

			if ( null === $largest || $lines[ $id ]['refund_total'] > $lines[ $largest ]['refund_total'] ) {
				$largest = $id;
			}
		}

		$rest = self::round( $total - self::lines_total( $lines ) );

		if ( null !== $largest && 0.0 !== $rest ) {
			$lines[ $largest ]['refund_total'] = self::round( max( 0, $lines[ $largest ]['refund_total'] + $rest ) );
		}

		return $lines;
	}

	/**
	 * Refund money on an order: through the gateway when it can refund,
	 * otherwise (or when the gateway fails) recorded for the store to pay
	 * back by hand. Never claims a refund that did not happen. Lines that add
	 * up to more than the order has left to refund are scaled down; units of
	 * free items (nothing to pay back) are recorded with a zero refund.
	 *
	 * @param WC_Order  $order   Order.
	 * @param array     $lines   Refund lines (item id => qty, refund_total, refund_tax).
	 * @param string    $reason  Refund reason (shown in the order).
	 * @param bool      $restock Whether WooCommerce restocks the refunded units.
	 * @param bool|null $quiet   Whether WooCommerce's "Refunded order" email stays off: null = when the plugin's own email that tells the customer is on; true = always (the caller tells the customer).
	 * @return array refund (WC_Order_Refund|null), amount, manual (bool), error (string).
	 */
	public static function refund( WC_Order $order, array $lines, $reason, $restock = false, $quiet = null ) {
		$amount = min( self::lines_total( $lines ), max( 0, (float) $order->get_remaining_refund_amount() ) );
		$result = array(
			'refund' => null,
			'amount' => self::round( $amount ),
			'manual' => false,
			'error'  => '',
		);

		$lines = self::scale_lines( $lines, $amount );
		$units = false;

		foreach ( $lines as $line ) {
			if ( ! empty( $line['qty'] ) ) {
				$units = true;
			}
		}

		if ( $amount <= 0 && ! $units ) {
			return $result;
		}

		$args = array(
			'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
			'reason'         => $reason,
			'order_id'       => $order->get_id(),
			'line_items'     => $lines,
			'refund_payment' => false,
			'restock_items'  => (bool) $restock,
		);

		if ( $amount <= 0 ) {
			// Nothing to pay back (a free item): the units are recorded only.
			self::$refunding = true;

			try {
				$refund = wc_create_refund( $args );
			} finally {
				self::$refunding = false;
			}

			if ( is_wp_error( $refund ) ) {
				$result['error'] = $refund->get_error_message();
			} else {
				$result['refund'] = $refund;
			}

			return $result;
		}

		try {
			if ( self::gateway_can_refund( $order ) && ! self::is_authorized_only( $order ) ) {
				self::$refunding        = true === $quiet || ( null === $quiet && self::customer_told( $order ) );
				$args['refund_payment'] = true;
				$refund                 = wc_create_refund( $args );

				if ( ! is_wp_error( $refund ) ) {
					$result['refund'] = $refund;

					return $result;
				}

				$result['error'] = $refund->get_error_message();
			}

			// Recorded only: the store pays it back by hand, so WooCommerce's
			// email never tells the customer it was refunded.
			self::$refunding        = true;
			$args['refund_payment'] = false;
			$refund                 = wc_create_refund( $args );
		} finally {
			self::$refunding = false;
		}

		if ( is_wp_error( $refund ) ) {
			$result['error'] = $refund->get_error_message();

			return $result;
		}

		$result['refund'] = $refund;
		$result['manual'] = true;

		$due = (float) $order->get_meta( WPDEVART_CEO_Order::META_MANUAL_REFUND ) + $amount;
		$order->update_meta_data( WPDEVART_CEO_Order::META_MANUAL_REFUND, wc_format_decimal( $due, wc_get_price_decimals() ) );
		$order->save_meta_data();

		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: error message or reason. */
				__( 'Manual refund needed: %1$s was recorded as refunded, but the payment method did not send the money back (%2$s). Please refund it to the customer yourself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
				'' !== $result['error'] ? $result['error'] : __( 'this payment method cannot refund automatically', 'wpdevart-cancel-edit-orders-for-woocommerce' )
			)
		);

		/**
		 * Fires when a refund was recorded but the store must pay it back by hand.
		 *
		 * @param WC_Order $order  Order.
		 * @param float    $amount Amount to pay back.
		 * @param string   $error  Gateway error, if any.
		 */
		do_action( 'wpdevart_ceo_manual_refund_needed', $order, $amount, $result['error'] );

		return $result;
	}

	/**
	 * Record a refund on an order without sending money back through the
	 * payment method (the customer gets it another way, such as store
	 * credit): WooCommerce's "Refunded order" email stays off and the order
	 * is not flagged "Manual refund needed".
	 *
	 * @since API level 2.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $lines   Refund lines.
	 * @param string   $reason  Refund reason.
	 * @param bool     $restock Whether WooCommerce restocks the refunded units.
	 * @return array refund (WC_Order_Refund|null), amount, manual (false), error (string).
	 */
	public static function record_refund( WC_Order $order, array $lines, $reason, $restock = false ) {
		$amount = min( self::lines_total( $lines ), max( 0, (float) $order->get_remaining_refund_amount() ) );
		$result = array(
			'refund' => null,
			'amount' => self::round( $amount ),
			'manual' => false,
			'error'  => '',
		);

		if ( $amount <= 0 ) {
			return $result;
		}

		self::$refunding = true;

		try {
			$refund = wc_create_refund(
				array(
					'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
					'reason'         => $reason,
					'order_id'       => $order->get_id(),
					'line_items'     => self::scale_lines( $lines, $amount ),
					'refund_payment' => false,
					'restock_items'  => (bool) $restock,
				)
			);
		} finally {
			self::$refunding = false;
		}

		if ( is_wp_error( $refund ) ) {
			$result['error'] = $refund->get_error_message();
		} else {
			$result['refund'] = $refund;
		}

		return $result;
	}

	/**
	 * Whether the plugin's own email tells the customer about a refund on
	 * this order: "Order cancelled" while the order is being cancelled,
	 * "Order changed" otherwise.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function customer_told( WC_Order $order ) {
		$class = 'yes' === $order->get_meta( '_wpdevart_ceo_cancelling' ) ? 'WPDEVART_CEO_Email_Order_Cancelled' : 'WPDEVART_CEO_Email_Order_Changed';

		return WPDEVART_CEO_Emails::is_enabled( $class );
	}

	/**
	 * Mark refunds the plugin creates (before they are saved), so their
	 * emails can be recognised even when WooCommerce sends emails later.
	 *
	 * @param WC_Order_Refund $refund Refund being created.
	 */
	public function mark_refund( $refund ) {
		if ( self::$refunding && $refund instanceof WC_Order_Refund ) {
			$refund->update_meta_data( '_wpdevart_ceo_refund', 'yes' );
		}
	}

	/**
	 * WooCommerce's "Refunded order" email stays off for the plugin's own
	 * refunds while the plugin's email tells the customer instead (the change
	 * email, or the Cancelled email listing the refund), and for refunds the
	 * store still has to pay back by hand.
	 *
	 * @param bool          $enabled Whether the email is enabled.
	 * @param WC_Order|null $order   Order.
	 * @param WC_Email|null $email   Email object.
	 * @return bool
	 */
	public function quiet_refund_email( $enabled, $order = null, $email = null ) {
		if ( ! $enabled ) {
			return $enabled;
		}

		if ( self::$refunding ) {
			return false;
		}

		$refund = $email instanceof WC_Email && isset( $email->refund ) ? $email->refund : null;

		return $refund instanceof WC_Order_Refund && 'yes' === $refund->get_meta( '_wpdevart_ceo_refund' ) ? false : $enabled;
	}

	/* Difference orders --------------------------------------------------- */

	/**
	 * Where a difference order is taxed: the order's address, as WooCommerce
	 * works it out for an order without shipping lines (a difference order
	 * has none).
	 *
	 * @param WC_Order $order Changed order (its addresses are copied).
	 * @return array country, state, postcode, city.
	 */
	private static function tax_location( WC_Order $order ) {
		$based_on = get_option( 'woocommerce_tax_based_on' );

		if ( 'shipping' === $based_on && ! $order->get_shipping_country() ) {
			$based_on = 'billing';
		}

		$address  = (array) $order->get_address( 'billing' === $based_on ? 'billing' : 'shipping' );
		$location = array();

		foreach ( array( 'country', 'state', 'postcode', 'city' ) as $key ) {
			$location[ $key ] = isset( $address[ $key ] ) ? (string) $address[ $key ] : '';
		}

		if ( 'base' === $based_on || '' === $location['country'] ) {
			$location = array(
				'country'  => WC()->countries->get_base_country(),
				'state'    => WC()->countries->get_base_state(),
				'postcode' => WC()->countries->get_base_postcode(),
				'city'     => WC()->countries->get_base_city(),
			);
		}

		/** This filter is documented in WooCommerce: includes/abstracts/abstract-wc-order.php */
		return (array) apply_filters( 'woocommerce_order_get_tax_location', $location, $order );
	}

	/**
	 * Tax WooCommerce adds to one line of a difference order.
	 *
	 * @param WC_Order $order      Changed order.
	 * @param float    $amount     Line total excluding tax.
	 * @param string   $tax_class  Tax class.
	 * @param string   $tax_status taxable|shipping|none.
	 * @return float
	 */
	private static function line_tax( WC_Order $order, $amount, $tax_class, $tax_status ) {
		if ( ! wc_tax_enabled() || 'taxable' !== $tax_status || '0' === (string) $tax_class || $amount <= 0 ) {
			return 0.0;
		}

		/** This filter is documented in WooCommerce: includes/abstracts/abstract-wc-order.php */
		if ( apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) {
			return 0.0;
		}

		$location              = self::tax_location( $order );
		$location['tax_class'] = (string) $tax_class;
		$tax                   = 0.0;

		foreach ( WC_Tax::calc_tax( $amount, WC_Tax::find_rates( $location ), false ) as $rate_tax ) {
			$tax += 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ? (float) $rate_tax : (float) wc_round_tax_total( $rate_tax );
		}

		return $tax;
	}

	/**
	 * What a difference order will cost, tax included, worked out the way
	 * WooCommerce totals it (today's tax rates at the order's address).
	 *
	 * @param WC_Order $parent The changed order.
	 * @param array    $lines  Product lines: array( product => WC_Product, qty => int, price => optional unit price excluding tax (since API level 2) ).
	 * @param array    $fees   Fee lines: array( name, amount (excl. tax), tax_class, taxable ).
	 * @return float
	 */
	public static function difference_total( WC_Order $parent, array $lines, array $fees ) {
		$total = 0.0;

		foreach ( $lines as $line ) {
			if ( isset( $line['product'] ) && $line['product'] instanceof WC_Product && (int) $line['qty'] > 0 ) {
				$excl   = self::round( isset( $line['price'] ) ? (float) $line['price'] * (int) $line['qty'] : wc_get_price_excluding_tax( $line['product'], array( 'qty' => (int) $line['qty'] ) ) );
				$total += $excl + self::line_tax( $parent, $excl, $line['product']->get_tax_class(), $line['product']->get_tax_status() );
			}
		}

		foreach ( $fees as $fee ) {
			$excl   = self::round( isset( $fee['amount'] ) ? $fee['amount'] : 0 );
			$total += $excl + self::line_tax( $parent, $excl, isset( $fee['tax_class'] ) ? (string) $fee['tax_class'] : '', isset( $fee['taxable'] ) && ! $fee['taxable'] ? 'none' : 'taxable' );
		}

		return self::round( $total );
	}

	/**
	 * Create the linked order a customer pays for a change that costs more.
	 *
	 * @param WC_Order   $parent  The changed order.
	 * @param array      $lines   Product lines: array( product => WC_Product, qty => int, price => optional unit price excluding tax (since API level 2) ).
	 * @param array      $fees    Fee lines: array( name, amount (excl. tax), tax_class ).
	 * @param array      $pending The change applied to the parent once paid.
	 * @param float|null $expect  Total the customer confirmed: another total removes the order again and returns an error.
	 * @return WC_Order|WP_Error
	 */
	public static function create_difference_order( WC_Order $parent, array $lines, array $fees, array $pending, $expect = null ) {
		$child = wc_create_order(
			array(
				'customer_id' => $parent->get_customer_id(),
				'created_via' => WPDEVART_CEO_Order::CREATED_VIA,
				'status'      => 'pending',
			)
		);

		if ( is_wp_error( $child ) || ! $child instanceof WC_Order ) {
			return is_wp_error( $child ) ? $child : new WP_Error( 'wpdevart_ceo_child', __( 'The payment for the change could not be prepared.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		// Address props one by one (WC_Order::set_billing_address() needs
		// WooCommerce 7.1).
		$address = array();

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( (array) $parent->get_address( $type ) as $key => $value ) {
				$address[ $type . '_' . $key ] = $value;
			}
		}

		$child->set_props( $address );
		$child->set_currency( $parent->get_currency() );
		$child->set_prices_include_tax( $parent->get_prices_include_tax() );
		$child->set_customer_ip_address( $parent->get_customer_ip_address() );
		$child->set_customer_user_agent( $parent->get_customer_user_agent() );
		$child->update_meta_data( WPDEVART_CEO_Order::META_PARENT, $parent->get_id() );
		$child->update_meta_data( WPDEVART_CEO_Order::META_PENDING, $pending );

		if ( 'yes' === $parent->get_meta( 'is_vat_exempt' ) ) {
			$child->update_meta_data( 'is_vat_exempt', 'yes' );
		}

		foreach ( $lines as $line ) {
			if ( isset( $line['product'] ) && $line['product'] instanceof WC_Product && (int) $line['qty'] > 0 ) {
				// An own unit price (excluding tax), such as a discounted suggestion.
				$own = isset( $line['price'] ) ? array(
					'subtotal' => (float) $line['price'] * (int) $line['qty'],
					'total'    => (float) $line['price'] * (int) $line['qty'],
				) : array();

				$child->add_product( $line['product'], (int) $line['qty'], $own );
			}
		}

		foreach ( $fees as $fee ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( (string) $fee['name'] );
			$item->set_amount( wc_format_decimal( (float) $fee['amount'], wc_get_price_decimals() ) );
			$item->set_total( wc_format_decimal( (float) $fee['amount'], wc_get_price_decimals() ) );
			$item->set_tax_class( isset( $fee['tax_class'] ) ? (string) $fee['tax_class'] : '' );
			$item->set_tax_status( isset( $fee['taxable'] ) && ! $fee['taxable'] ? 'none' : 'taxable' );
			$child->add_item( $item );
		}

		$child->calculate_totals( wc_tax_enabled() );

		// The customer confirmed another amount: never ask for a different one.
		if ( null !== $expect && self::round( abs( (float) $child->get_total() - (float) $expect ) ) > 0.01 ) {
			$child->delete( true );

			return new WP_Error( 'wpdevart_ceo_changed', __( 'Prices or stock changed in the meantime. Please check the change again.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		/* translators: %s: number of the changed order. */
		$child->add_order_note( sprintf( __( 'Payment for a change to order #%s. Items on this order ship together with that order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $parent->get_order_number() ) );
		$child->save();

		$children   = WPDEVART_CEO_Order::children( $parent );
		$children[] = $child->get_id();
		$parent->update_meta_data( WPDEVART_CEO_Order::META_CHILDREN, array_values( array_unique( $children ) ) );
		$parent->save_meta_data();

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( self::pay_until( $child ), self::EXPIRE_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
		}

		/**
		 * Fires after a difference order was created for a change that costs more.
		 *
		 * @param WC_Order $child  Difference order (pending, with a pay link).
		 * @param WC_Order $parent Changed order.
		 */
		do_action( 'wpdevart_ceo_difference_created', $child, $parent );

		return $child;
	}

	/**
	 * The parent of a difference order.
	 *
	 * @param WC_Order $child Difference order.
	 * @return WC_Order|null
	 */
	public static function parent_of( WC_Order $child ) {
		$id = (int) $child->get_meta( WPDEVART_CEO_Order::META_PARENT );

		return $id ? WPDEVART_CEO_Order::get( $id ) : null;
	}

	/**
	 * Until when a difference order can be paid: the time set for paying,
	 * and for a change the customer made, no later than the end of the
	 * order's time to change (the store packs the order after that).
	 *
	 * @param WC_Order $child Difference order.
	 * @return int Timestamp.
	 */
	public static function pay_until( WC_Order $child ) {
		$created = $child->get_date_created();
		$until   = ( $created ? $created->getTimestamp() : time() ) + max( 1, absint( wpdevart_ceo_get_option( 'pay_hours', 24 ) ) ) * HOUR_IN_SECONDS;
		$pending = $child->get_meta( WPDEVART_CEO_Order::META_PENDING );
		$parent  = self::parent_of( $child );

		if ( $parent && ! ( is_array( $pending ) && isset( $pending['actor'] ) && 'admin' === $pending['actor'] ) ) {
			$until = min( $until, max( WPDEVART_CEO_Window::deadline( $parent, 'change' ), WPDEVART_CEO_Window::deadline( $parent, 'cancel' ) ) );
		}

		return (int) $until;
	}

	/**
	 * A difference order waits for the customer: WooCommerce never cancels it
	 * as an abandoned unpaid order (it expires on its own schedule).
	 *
	 * @param bool     $cancel Whether WooCommerce cancels it.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function keep_unpaid( $cancel, $order ) {
		return $order instanceof WC_Order && WPDEVART_CEO_Order::is_difference_order( $order ) ? false : $cancel;
	}

	/**
	 * Customers cannot cancel a difference order from My Account.
	 *
	 * @param string[]      $statuses Statuses that allow cancelling.
	 * @param WC_Order|null $order    Order.
	 * @return string[]
	 */
	public function no_customer_cancel( $statuses, $order = null ) {
		return $order instanceof WC_Order && WPDEVART_CEO_Order::is_difference_order( $order ) ? array() : $statuses;
	}

	/**
	 * A difference order can be paid only in time and while its order can
	 * still take the change (not shipped, not cancelled, still open, no
	 * cancellation request waiting): no pay button, and the pay page refuses
	 * it.
	 *
	 * @param bool          $needs Whether the order needs payment.
	 * @param WC_Order|null $order Order.
	 * @return bool
	 */
	public function payable_in_time( $needs, $order = null ) {
		if ( ! $needs || ! $order instanceof WC_Order || ! WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return $needs;
		}

		// A payment started in time may finish when the customer comes back from
		// the payment page: gateways (Stripe's redirect and 3D Secure return)
		// record it there only while the order needs payment. One that came too
		// late is refunded once recorded (apply_paid()).
		if ( self::is_gateway_return( $order ) ) {
			return $needs;
		}

		$parent = self::parent_of( $order );

		return $parent && time() < self::pay_until( $order ) && ! $parent->has_status( WPDEVART_CEO_Statuses::CANCEL_REQUEST ) && WPDEVART_CEO_Changes::takes_paid_change( $parent, $order );
	}

	/**
	 * Whether this request is the customer coming back from the payment page
	 * to this difference order's order received page, before the page is
	 * built: a plain page load (no form, no REST or AJAX call, not the pay
	 * page) for this very order. Gateways process the return on WordPress's
	 * "wp" hook; the page itself, its pay buttons and every pay form keep the
	 * plugin's limits.
	 *
	 * @param WC_Order $order Difference order.
	 * @return bool
	 */
	private static function is_gateway_return( WC_Order $order ) {
		global $wp;

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'GET' !== $method || did_action( 'template_redirect' ) || wp_doing_ajax() || ! function_exists( 'WC' ) || ! WC()->query || WC()->is_rest_api_request() || ! $wp instanceof WP ) {
			return false;
		}

		$vars = WC()->query->get_query_vars();
		$var  = isset( $vars['order-received'] ) ? $vars['order-received'] : 'order-received';
		$pay  = isset( $vars['order-pay'] ) ? $vars['order-pay'] : 'order-pay';

		return ! isset( $wp->query_vars[ $pay ] ) && isset( $wp->query_vars[ $var ] ) && absint( $wp->query_vars[ $var ] ) === (int) $order->get_id();
	}

	/**
	 * A difference order is paid only with payment methods that take the
	 * money at once, on its pay page and through the Store API: cash on
	 * delivery would apply the change with nothing paid, bank transfer or
	 * cheque would leave it waiting with no instructions sent, and a bank
	 * debit or voucher would arrive days later, after the time to change
	 * (the change is then refused and the payment refunded).
	 *
	 * @param array $gateways Available gateways keyed by id.
	 * @return array
	 */
	public function online_gateways_only( $gateways ) {
		if ( ! is_array( $gateways ) || ! self::paying_difference_order() ) {
			return $gateways;
		}

		foreach ( array_merge( self::OFFLINE_METHODS, self::DELAYED_METHODS ) as $id ) {
			unset( $gateways[ $id ] );
		}

		return $gateways;
	}

	/**
	 * Whether this request pays a difference order: its pay page, or the
	 * Store API's route that pays an existing order (/wc/store/v1/checkout/ID).
	 *
	 * @return bool
	 */
	private static function paying_difference_order() {
		global $wp;

		if ( ! $wp instanceof WP || ! function_exists( 'WC' ) || ! WC()->query ) {
			return false;
		}

		$id   = 0;
		$vars = WC()->query->get_query_vars();
		$var  = isset( $vars['order-pay'] ) ? $vars['order-pay'] : 'order-pay';

		if ( isset( $wp->query_vars[ $var ] ) ) {
			$id = absint( $wp->query_vars[ $var ] );
		} elseif ( isset( $wp->query_vars['rest_route'] ) && preg_match( '#^/wc/store(?:/v\d+)?/checkout/(\d+)#', (string) $wp->query_vars['rest_route'], $match ) ) {
			$id = absint( $match[1] );
		}

		$order = $id ? WPDEVART_CEO_Order::get( $id ) : null;

		return $order && WPDEVART_CEO_Order::is_difference_order( $order );
	}

	/**
	 * WooCommerce's own order emails stay off for difference orders: the
	 * plugin's "order changed" email covers them.
	 *
	 * @param bool          $enabled Whether the email is enabled.
	 * @param WC_Order|null $order   Order.
	 * @return bool
	 */
	public function no_order_email( $enabled, $order = null ) {
		return $order instanceof WC_Order && WPDEVART_CEO_Order::is_difference_order( $order ) ? false : $enabled;
	}

	/**
	 * A difference order was paid (apply the change) or cancelled (drop it
	 * for good); an order that leaves the statuses customers change orders in
	 * drops the changes still waiting for payment.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( $order_id );

		if ( ! $order ) {
			return;
		}

		if ( ! WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			$open = array_merge( WPDEVART_CEO_Window::open_statuses(), array( WPDEVART_CEO_Statuses::CANCEL_REQUEST, WPDEVART_CEO_Statuses::CHANGE_REQUEST ) );

			if ( ! in_array( $to, $open, true ) && WPDEVART_CEO_Order::unpaid_children( $order ) ) {
				WPDEVART_CEO_Changes::cancel_unpaid_children( $order, __( 'The order it was created for can no longer be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			}

			return;
		}

		if ( in_array( $to, wc_get_is_paid_statuses(), true ) && ! in_array( $from, wc_get_is_paid_statuses(), true ) ) {
			self::apply_paid( $order );
		} elseif ( 'on-hold' === $to && self::is_authorized_only( $order ) && self::parent_of( $order ) ) {
			// The card payment is only authorised (the store captures payments
			// later): the change is made once the store captures it in time.
			WPDEVART_CEO_Order::note(
				self::parent_of( $order ),
				sprintf(
					/* translators: 1: difference order number, 2: date and time. */
					__( 'The difference order #%1$s is authorised, not paid yet: capture its payment before %2$s to make the change. Otherwise it is cancelled and the authorisation released.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					$order->get_order_number(),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), self::pay_until( $order ) )
				)
			);
		} elseif ( 'cancelled' === $to && '' === (string) $order->get_meta( '_wpdevart_ceo_applied' ) ) {
			// Cancelled for good: a payment that still arrives later is
			// refunded, never applied (the customer may have changed the
			// order another way since).
			$order->update_meta_data( '_wpdevart_ceo_void', time() );
			$order->save_meta_data();

			$parent = self::parent_of( $order );

			if ( $parent ) {
				WPDEVART_CEO_Order::note(
					$parent,
					/* translators: %s: difference order number. */
					sprintf( __( 'The difference order #%s was cancelled: the change it was created for was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() )
				);
				WPDEVART_CEO_Window::flush( $parent->get_id() );
			}

			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::EXPIRE_HOOK, array( (int) $order->get_id() ), 'wpdevart-ceo' );
			}
		}
	}

	/**
	 * Apply the change a paid difference order paid for, once. A payment
	 * that came too late (the order shipped, was cancelled or its time to
	 * change ended, or the difference order was cancelled already), or "paid"
	 * with cash on delivery, makes no change: it is refunded instead.
	 *
	 * @param WC_Order $child Paid difference order.
	 * @return bool Whether the change was applied now.
	 */
	public static function apply_paid( WC_Order $child ) {
		if ( '' !== (string) $child->get_meta( '_wpdevart_ceo_applied' ) ) {
			return false;
		}

		$parent = self::parent_of( $child );

		$child->update_meta_data( '_wpdevart_ceo_applied', time() );
		$child->save_meta_data();

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::EXPIRE_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
		}

		if ( 'cod' === $child->get_payment_method() ) {
			self::refuse_later( $child, 'cod' );

			return false;
		}

		if ( ! $parent || '' !== (string) $child->get_meta( '_wpdevart_ceo_void' ) ) {
			self::refuse_later( $child, 'late' );

			return false;
		}

		$pending = $child->get_meta( WPDEVART_CEO_Order::META_PENDING );
		$pending = is_array( $pending ) ? $pending : array();
		$applied = WPDEVART_CEO_Changes::apply_paid_change( $parent, $child, $pending );

		if ( is_wp_error( $applied ) && 'wpdevart_ceo_too_late' === $applied->get_error_code() ) {
			self::refuse_later( $child, 'late' );

			return false;
		}

		if ( is_wp_error( $applied ) ) {
			// The order was busy: try again in a minute (the payment is safe).
			$child->delete_meta_data( '_wpdevart_ceo_applied' );
			$child->save_meta_data();

			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::RETRY_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
			}

			return false;
		}

		WPDEVART_CEO_Stats::add( array( 'collected' => (float) $child->get_total() ), $child->get_currency() );

		/**
		 * Fires after a difference order was paid and its change applied.
		 *
		 * @param WC_Order $child   Difference order.
		 * @param WC_Order $parent  Changed order.
		 * @param array    $pending The change.
		 */
		do_action( 'wpdevart_ceo_difference_paid', $child, $parent, $pending );

		return true;
	}

	/**
	 * Mark a paid difference order whose change is not made, and refund it
	 * once the payment itself is complete (refunding and cancelling inside
	 * the payment would let WooCommerce take the stock again afterwards).
	 *
	 * @param WC_Order $child Difference order.
	 * @param string   $why   late|cod.
	 */
	private static function refuse_later( WC_Order $child, $why ) {
		$child->update_meta_data( '_wpdevart_ceo_refused', $why );
		$child->save_meta_data();

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::REFUSE_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
		} else {
			self::refuse_paid( $child->get_id() );
		}
	}

	/**
	 * Undo a difference order whose change was not made: refund what was
	 * paid (through the payment method, or flagged for the store), cancel it
	 * (its items go back in stock) and tell the customer why.
	 *
	 * @param int $child_id Difference order id.
	 */
	public static function refuse_paid( $child_id ) {
		$child = WPDEVART_CEO_Order::get( $child_id );

		// Once only: a child the store later set back to a paid status by hand
		// is theirs to handle.
		if ( ! $child || '' === (string) $child->get_meta( '_wpdevart_ceo_refused' ) || '' !== (string) $child->get_meta( '_wpdevart_ceo_refused_done' ) || $child->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return;
		}

		$parent = self::parent_of( $child );
		$number = $parent ? $parent->get_order_number() : (string) $child->get_meta( WPDEVART_CEO_Order::META_PARENT );

		if ( 'cod' === $child->get_meta( '_wpdevart_ceo_refused' ) ) {
			$child->update_status( 'cancelled', __( 'Cash on delivery cannot pay for a change: the change was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			/* translators: %s: number of the changed order. */
			$customer = sprintf( __( 'Cash on delivery cannot pay for a change to order #%s, so the change was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $number );
			/* translators: %s: difference order number. */
			$store = sprintf( __( 'Difference order #%s was placed with cash on delivery, which takes no money for a change: it was cancelled and the change was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number() );
		} else {
			$child->update_meta_data( '_wpdevart_ceo_cancelling', 'yes' );
			$child->save_meta_data();

			$refund = self::refund( $child, self::full_refund_lines( $child ), __( 'Paid too late: the change was not made', 'wpdevart-cancel-edit-orders-for-woocommerce' ), false, true );
			$back   = $refund['refund'] && ! $refund['manual'];

			if ( ! $refund['refund'] && '' !== $refund['error'] ) {
				/* translators: %s: error message. */
				$child->add_order_note( sprintf( __( 'The refund could not be recorded: %s. Please refund the customer yourself.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $refund['error'] ) );
			}

			$child = WPDEVART_CEO_Order::get( $child->get_id() );
			$child->update_status( 'cancelled', __( 'Paid after the order could no longer be changed: the change was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
			$child->delete_meta_data( '_wpdevart_ceo_cancelling' );
			$child->save_meta_data();

			$customer = $back
				/* translators: %s: number of the changed order. */
				? sprintf( __( 'Your payment for the change to order #%s came after the order could no longer be changed, so the change was not made. Your payment was refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $number )
				/* translators: %s: number of the changed order. */
				: sprintf( __( 'Your payment for the change to order #%s came after the order could no longer be changed, so the change was not made. We will refund your payment.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $number );
			$store    = $back
				/* translators: %s: difference order number. */
				? sprintf( __( 'Difference order #%s was paid after this order could no longer be changed (shipped, cancelled, or its time to change ended): the change was not made and the payment was refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number() )
				/* translators: %s: difference order number. */
				: sprintf( __( 'Difference order #%s was paid after this order could no longer be changed (shipped, cancelled, or its time to change ended): the change was not made. Please refund its payment by hand.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $child->get_order_number() );
		}

		$finished = WPDEVART_CEO_Order::get( $child->get_id() );

		if ( $finished ) {
			$finished->update_meta_data( '_wpdevart_ceo_refused_done', time() );
			$finished->save_meta_data();
		}

		// WooCommerce's "Customer note" email tells the customer why.
		$child->add_order_note( $customer, 1 );

		if ( $parent ) {
			$parent->add_order_note( $store );
			WPDEVART_CEO_Window::flush( $parent->get_id() );
		}
	}

	/**
	 * Retry a paid change that found the order busy.
	 *
	 * @param int $child_id Difference order id.
	 */
	public static function retry_paid( $child_id ) {
		$child = WPDEVART_CEO_Order::get( $child_id );

		if ( $child && $child->is_paid() ) {
			self::apply_paid( $child );
		}
	}

	/**
	 * Cancel a difference order that was not paid in time (its time moves
	 * on when the store gave the customer more time to change).
	 *
	 * @param int $child_id Difference order id.
	 */
	public static function expire( $child_id ) {
		$child = WPDEVART_CEO_Order::get( $child_id );

		if ( ! $child || ! WPDEVART_CEO_Order::awaits_payment( $child ) ) {
			return;
		}

		$until = self::pay_until( $child );

		if ( time() < $until ) {
			if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::EXPIRE_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
				as_schedule_single_action( $until, self::EXPIRE_HOOK, array( (int) $child->get_id() ), 'wpdevart-ceo' );
			}

			return;
		}

		$child->update_status( 'cancelled', __( 'Not paid in time: the change it was created for was not made.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

		$parent = self::parent_of( $child );

		/**
		 * Fires after an unpaid difference order expired.
		 *
		 * @param WC_Order      $child  Difference order (now cancelled).
		 * @param WC_Order|null $parent Changed order.
		 */
		do_action( 'wpdevart_ceo_difference_expired', $child, $parent );
	}
}
