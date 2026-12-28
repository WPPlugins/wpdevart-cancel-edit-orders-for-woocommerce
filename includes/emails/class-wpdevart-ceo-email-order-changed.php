<?php
/**
 * Email "Order changed" (to the customer): what changed, what was refunded,
 * and a pay button when the change costs more.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order changed email.
 */
class WPDEVART_CEO_Email_Order_Changed extends WPDEVART_CEO_Email {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'wpdevart_ceo_order_changed';
		$this->customer_email = true;
		$this->title          = __( 'Order changed', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$this->description    = __( 'Sent to the customer after their order was changed: items, address or an approved request. When a change costs more, it carries the button to pay the difference.', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your {site_title} order #{order_number} has been changed', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your order has been changed', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default subject of a change that waits for its payment.
	 *
	 * @return string
	 */
	public function get_default_subject_pay() {
		return __( 'Complete the change to your {site_title} order #{order_number}', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Default heading of a change that waits for its payment.
	 *
	 * @return string
	 */
	public function get_default_heading_pay() {
		return __( 'Complete the change to your order', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Settings fields: WooCommerce's, plus a subject and a heading for a
	 * change that waits for its payment (after the heading field).
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$placeholders = sprintf(
			/* translators: %s: list of placeholders. */
			__( 'Available placeholders: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_keys( $this->placeholders ) ) ) . '</code>'
		);
		$fields       = array();

		foreach ( $this->form_fields as $key => $field ) {
			$fields[ $key ] = $field;

			if ( 'heading' !== $key ) {
				continue;
			}

			$fields['subject_pay'] = array(
				'title'       => __( 'Subject (payment needed)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholders,
				'placeholder' => $this->get_default_subject_pay(),
				'default'     => '',
			);
			$fields['heading_pay'] = array(
				'title'       => __( 'Email heading (payment needed)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholders,
				'placeholder' => $this->get_default_heading_pay(),
				'default'     => '',
			);
		}

		$this->form_fields = $fields;
	}

	/**
	 * Subject: a change that waits for its payment says so.
	 *
	 * @return string
	 */
	public function get_subject() {
		if ( $this->ctx( 'pending_only', false ) ) {
			return apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $this->get_option( 'subject_pay', $this->get_default_subject_pay() ) ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email filter, as in WC_Email.
		}

		return parent::get_subject();
	}

	/**
	 * Heading: a change that waits for its payment says so.
	 *
	 * @return string
	 */
	public function get_heading() {
		if ( $this->ctx( 'pending_only', false ) ) {
			return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $this->get_option( 'heading_pay', $this->get_default_heading_pay() ) ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email filter, as in WC_Email.
		}

		return parent::get_heading();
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
		}

		$button = array();

		if ( '' !== (string) $this->ctx( 'pay_url' ) ) {
			$button = array(
				'url'   => (string) $this->ctx( 'pay_url' ),
				/* translators: %s: amount. */
				'label' => sprintf( __( 'Pay %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $this->money( (float) $this->ctx( 'pay_amount', 0 ) ) ),
			);
			$note  .= ( '' !== $note ? ' ' : '' ) . ( $this->ctx( 'pending_only', false )
				? __( 'The change is made once the difference is paid. Until then your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
				: __( 'The changes that cost more are made once the difference is paid.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		return array(
			'intro'  => $this->ctx( 'pending_only', false )
				? __( 'Thank you. To complete the change to your order, please pay the difference:', 'wpdevart-cancel-edit-orders-for-woocommerce' )
				: __( 'Your order has been changed:', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'lines'  => $this->summary(),
			'button' => $button,
			'note'   => $note,
		);
	}
}
