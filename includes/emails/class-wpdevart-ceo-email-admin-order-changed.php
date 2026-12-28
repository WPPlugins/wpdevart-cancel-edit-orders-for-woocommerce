<?php
/**
 * Email "Customer changed an order" (to the store).
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer changed an order email.
 */
class WPDEVART_CEO_Email_Admin_Order_Changed extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_admin_order_changed';
		$this->customer_email = false;
		$this->title          = __( 'Customer changed an order', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the store when a customer changes items, an address or the order note.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Order #{order_number} was changed by the customer', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Order changed by the customer', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Body.
	 *
	 * @return array
	 */
	public function body() {
		$notes  = array();
		$refund = (float) $this->ctx( 'refund', 0 );

		$by_hand = $this->ctx( 'by_hand', null );
		$by_hand = null === $by_hand ? null : min( $refund, (float) $by_hand );

		if ( $refund > 0 && $this->ctx( 'manual', false ) && null !== $by_hand && $by_hand > 0 && $by_hand < $refund ) {
			// Refunded from several orders: part automatically, part by hand.
			$notes[] = sprintf(
				/* translators: 1: amount refunded through the payment method, 2: amount the store pays back by hand. */
				__( '%1$s was refunded automatically. Please refund %2$s to the customer by hand: the payment method could not.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				$this->money( WPDEVART_CEO_Money::round( $refund - $by_hand ) ),
				$this->money( $by_hand )
			);
		} elseif ( $refund > 0 ) {
			$notes[] = $this->ctx( 'manual', false )
				/* translators: %s: amount. */
				? sprintf( __( 'Please refund %s to the customer by hand: the payment method could not.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( $refund ) )
				/* translators: %s: amount. */
				: sprintf( __( '%s was refunded automatically.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( $refund ) );
		}

		if ( (float) $this->ctx( 'pay_amount', 0 ) > 0 ) {
			/* translators: %s: amount. */
			$notes[] = sprintf( __( 'The customer was asked to pay %s for the change.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( (float) $this->ctx( 'pay_amount', 0 ) ) );
		}

		if ( $this->object instanceof WC_Order && $this->object->has_status( WPDEVART_CEO_Window::open_statuses() ) ) {
			$notes[] = __( 'If the order is already packed, check it against these changes.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return array(
			'intro'  => __( 'The customer changed their order:', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'lines'  => $this->summary(),
			'button' => $this->object instanceof WC_Order ? array(
				'url'   => $this->object->get_edit_order_url(),
				'label' => __( 'Open the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			) : array(),
			'note'   => implode( ' ', $notes ),
		);
	}
}
