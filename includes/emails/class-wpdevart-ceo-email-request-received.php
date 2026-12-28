<?php
/**
 * Email "Request received" (to the customer): their cancellation or change
 * request waits for the store.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Request received email.
 */
class WPDEVART_CEO_Email_Request_Received extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_request_received';
		$this->customer_email = true;
		$this->title          = __( 'Request received', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the customer after they asked to cancel a paid order, to change an address that changes the shipping cost or tax, or for another change.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'We received your request for order #{order_number}', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'We received your request', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Body.
	 *
	 * @return array
	 */
	public function body() {
		$cancel = 'change' !== $this->ctx( 'type', 'cancel' );
		$lines  = array();
		$text   = (string) $this->ctx( 'text' );

		// A request in the customer's own words (the premium "Need something else?" form).
		if ( ! $cancel && '' !== $text ) {
			return array(
				'intro' => __( 'We have received your request for a change to your order. We will email you as soon as we have looked at it. Your order is not packed until then.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				/* translators: %s: the customer's request, in their words. */
				'lines' => array( sprintf( __( 'Your request: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $text ) ),
			);
		}

		if ( $cancel && '' !== (string) $this->ctx( 'reason' ) ) {
			/* translators: %s: reason. */
			$lines[] = sprintf( __( 'Reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->ctx( 'reason' ) );
		}

		if ( ! $cancel && '' !== (string) $this->ctx( 'address' ) ) {
			/* translators: %s: new address. */
			$lines[] = sprintf( __( 'New address: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->ctx( 'address' ) );
		}

		return array(
			'intro' => $cancel
				? __( 'We have received your request to cancel your order. We will email you as soon as we have decided. Your order is not packed while we look at it.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
				: __( 'We have received your request to change the address of your order. It changes the shipping cost or tax, so we check it first and email you as soon as we have decided.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'lines' => $lines,
		);
	}
}
