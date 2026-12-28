<?php
/**
 * Email "Request declined" (to the customer), with the store's message.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Request declined email.
 */
class WPDEVART_CEO_Email_Request_Declined extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_request_declined';
		$this->customer_email = true;
		$this->title          = __( 'Request declined', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when you decline their cancellation or change request, with your message.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'About your request for order #{order_number}', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'We could not accept your request', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Body.
	 *
	 * @return array
	 */
	public function body() {
		$message = trim( (string) $this->ctx( 'message' ) );

		if ( 'change' === $this->ctx( 'type', 'cancel' ) ) {
			$intro = '' !== (string) $this->ctx( 'text' )
				? __( 'We could not make the change you asked for. Your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
				: __( 'We could not change the address of your order as you asked. Your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		} else {
			$intro = __( 'We could not cancel your order as you asked. Your order stays as it was and we will send it as planned.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return array(
			'intro'   => $intro,
			'message' => '' !== $message ? array( __( 'Our message', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $message ) : array(),
		);
	}
}
