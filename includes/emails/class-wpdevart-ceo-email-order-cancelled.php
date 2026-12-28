<?php
/**
 * Email "Order cancelled" (to the customer): the cancellation is confirmed,
 * with the refund. Sent for cancellations made through the plugin (by the
 * customer, the store approving a request, or the store cancelling it in the
 * order screen box); WooCommerce's own Cancelled order email to the customer is
 * skipped for these, so it is never sent twice.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order cancelled email.
 */
class WPDEVART_CEO_Email_Order_Cancelled extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_order_cancelled';
		$this->customer_email = true;
		$this->title          = __( 'Order cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when their order is cancelled through the plugin: by the customer, when you approve their request, or when you cancel it in the order screen box. It shows the refund. WooCommerce\'s own "Cancelled order" email to the customer is not sent for these orders.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your {site_title} order #{order_number} has been cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your order has been cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Body.
	 *
	 * @return array
	 */
	public function body() {
		$refund = (float) $this->ctx( 'refund', 0 );
		$note   = '';

		if ( $refund > 0 ) {
			$note = $this->ctx( 'manual', false )
				/* translators: %s: amount. */
				? sprintf( __( 'We will refund %s to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( $refund ) )
				/* translators: %s: amount. */
				: sprintf( __( '%s has been refunded to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( $refund ) );
		} elseif ( $this->ctx( 'authorized', false ) ) {
			$note = __( 'No money was taken: the amount reserved on your card is released.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		$lines  = array();
		$reason = (string) $this->ctx( 'reason' );

		if ( '' !== $reason ) {
			/* translators: %s: reason. */
			$lines[] = sprintf( __( 'Reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $reason );
		}

		if ( $this->ctx( 'approved', false ) ) {
			$intro = __( 'We have approved your request: your order has been cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		} elseif ( 'customer' === $this->ctx( 'actor', 'customer' ) ) {
			$intro = __( 'Your order has been cancelled as you asked.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		} else {
			$intro = __( 'Your order has been cancelled.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return array(
			'intro' => $intro,
			'lines' => $lines,
			'note'  => $note,
		);
	}
}
