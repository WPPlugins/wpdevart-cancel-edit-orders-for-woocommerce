<?php
/**
 * Email "Manual refund needed" (to the store): a refund was recorded but the
 * payment method could not send the money back.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manual refund needed email.
 */
class WPDEVART_CEO_Email_Admin_Manual_Refund extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_admin_manual_refund';
		$this->customer_email = false;
		$this->title          = __( 'Manual refund needed', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the store when a refund was recorded but the payment method (for example bank transfer) could not send the money back.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Refund order #{order_number} by hand', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Manual refund needed', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Body.
	 *
	 * @return array
	 */
	public function body() {
		$error = trim( (string) $this->ctx( 'error' ) );

		return array(
			'intro'  => sprintf(
				/* translators: %s: amount. */
				__( 'Please pay %s back to the customer yourself. The refund is recorded on the order, but the payment method did not send the money back.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				$this->money( (float) $this->ctx( 'amount', 0 ) )
			),
			/* translators: %s: error message. */
			'lines'  => '' !== $error ? array( sprintf( __( 'Payment method message: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $error ) ) : array(),
			'button' => $this->object instanceof WC_Order ? array(
				'url'   => $this->object->get_edit_order_url(),
				'label' => __( 'Open the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			) : array(),
			'note'   => __( 'When it is done, click "I refunded it" in the Cancel & Edit Orders box of the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
	}
}
