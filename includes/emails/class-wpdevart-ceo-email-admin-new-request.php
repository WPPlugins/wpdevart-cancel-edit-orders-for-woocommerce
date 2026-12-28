<?php
/**
 * Email "New request" (to the store): a customer asks to cancel an order or
 * to change an address; it waits on the Requests screen.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * New request email.
 */
class WPDEVART_CEO_Email_Admin_New_Request extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_admin_new_request';
		$this->customer_email = false;
		$this->title          = __( 'New cancellation or change request', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the store when a customer asks to cancel a paid order or to change an address that changes the shipping cost or tax.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: New request for order #{order_number}', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'A customer request is waiting', 'wpdevart-cancel-edit-orders-for-woocommerce' );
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
		$intro  = $cancel
			? __( 'The customer asked to cancel this order. It is not packed while you decide.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
			: __( 'The customer asked to change the address of this order. It changes the shipping cost or tax, so it waits for your approval.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		if ( ! $cancel && '' !== $text ) {
			// A request in the customer's own words (the premium "Need something else?" form).
			$intro = __( 'The customer asked for a change the plugin cannot make by itself. Make it on the order screen, then approve the request; or decline it with a message. The order is not packed until then.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
			/* translators: %s: the customer's request, in their words. */
			$lines[] = sprintf( __( 'Request: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $text );
		} elseif ( $cancel ) {
			if ( '' !== (string) $this->ctx( 'reason' ) ) {
				/* translators: %s: reason. */
				$lines[] = sprintf( __( 'Reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->ctx( 'reason' ) );
			}

			if ( '' !== (string) $this->ctx( 'comment' ) ) {
				/* translators: %s: customer's comment. */
				$lines[] = sprintf( __( 'Comment: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->ctx( 'comment' ) );
			}
		} elseif ( '' !== (string) $this->ctx( 'address' ) ) {
			/* translators: %s: new address. */
			$lines[] = sprintf( __( 'New address: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->ctx( 'address' ) );
		}

		return array(
			'intro'  => $intro,
			'lines'  => $lines,
			'button' => array(
				'url'   => $this->object instanceof WC_Order ? WPDEVART_CEO_Requests_Screen::url( $this->object ) : admin_url(),
				'label' => __( 'Approve or decline', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
		);
	}
}
