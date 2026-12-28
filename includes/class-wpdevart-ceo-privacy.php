<?php
/**
 * Privacy: the plugin's part of WooCommerce's personal data export and
 * erasure, and the suggested privacy policy text.
 *
 * What the plugin keeps about a customer: the cancellation reason they chose
 * (order meta, kept for the store's statistics; not personal once the order
 * is anonymised) and, while a request waits for the store, the request with
 * the customer's comment or the new address they asked for. Comments and
 * addresses also go into the order notes, which WooCommerce's own eraser
 * deletes. Nothing is sent to outside services; refunds go through the
 * store's payment method like any WooCommerce refund.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Personal data export, erasure and policy text.
 */
class WPDEVART_CEO_Privacy {

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'admin_init', array( $this, 'policy_text' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( $this, 'export' ), 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase' ) );
	}

	/**
	 * Add the plugin's data to each order of WooCommerce's personal data
	 * export (Tools › Export Personal Data).
	 *
	 * @param array    $data  Name/value pairs of the order.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public function export( $data, $order ) {
		$data = is_array( $data ) ? $data : array();

		if ( ! $order instanceof WC_Order ) {
			return $data;
		}

		$reason = (string) $order->get_meta( '_wpdevart_ceo_cancel_reason' );

		if ( '' !== $reason ) {
			$data[] = array(
				'name'  => __( 'Cancellation reason', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'value' => $reason,
			);
		}

		$request = WPDEVART_CEO_Order::get_request( $order );

		if ( $request ) {
			$fields = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();

			if ( 'cancel' === $request['type'] ) {
				$parts = array( __( 'Cancellation, waiting for the store', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

				if ( ! empty( $fields['reason'] ) ) {
					/* translators: %s: reason. */
					$parts[] = sprintf( __( 'Reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $fields['reason'] );
				}

				if ( ! empty( $fields['comment'] ) ) {
					/* translators: %s: customer's comment. */
					$parts[] = sprintf( __( 'Comment: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $fields['comment'] );
				}

				$value = implode( '. ', $parts );
			} elseif ( ! empty( $fields['text'] ) ) {
				/* translators: %s: the customer's request, in their words. */
				$value = sprintf( __( 'Change request, waiting for the store: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $fields['text'] );
			} else {
				$value = sprintf(
					/* translators: %s: new address. */
					__( 'Address change, waiting for the store: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					WC()->countries->get_formatted_address( isset( $fields['fields'] ) ? (array) $fields['fields'] : array(), ', ' )
				);
			}

			$data[] = array(
				'name'  => __( 'Open request', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'value' => $value,
			);
		}

		return $data;
	}

	/**
	 * WooCommerce removes the personal data of an order (Tools › Erase
	 * Personal Data, when "Remove personal data from orders" is on, or its
	 * retention rules): remove the comment, the addresses and the customer's
	 * own words of an open request. The order notes are deleted by
	 * WooCommerce itself.
	 *
	 * @param WC_Order $order Order.
	 */
	public function erase( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$request = WPDEVART_CEO_Order::get_request( $order );

		if ( ! $request ) {
			return;
		}

		$data = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();

		// The store still sees that the customer asked in their own words.
		if ( ! empty( $data['text'] ) ) {
			$data['text_erased'] = true;
		}

		unset( $data['comment'], $data['fields'], $data['old'], $data['text'] );

		$data['erased']  = true;
		$request['data'] = $data;

		$order->update_meta_data( WPDEVART_CEO_Order::META_REQUEST, $request );
		$order->save_meta_data();
	}

	/**
	 * Suggested text for the site's privacy policy (Settings › Privacy).
	 */
	public function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<div class="wp-suggested-text">'
			. '<p class="privacy-policy-tutorial">' . esc_html__( 'This plugin lets customers change or cancel their orders for a short time after they order. It sends no data to outside services: refunds go through your payment method, like any WooCommerce refund.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</p>'
			. '<h2>' . esc_html__( 'Changing or cancelling an order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</h2>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . ' </strong>'
			. esc_html__( 'When you change or cancel an order on our site, we save what you changed, the cancellation reason you chose and any comment you wrote with your order. If a change needs our approval, we keep your request, including a new address if you asked for one, until we approve or decline it. If you ordered without an account, we may ask for the email address of your order to confirm it is you, and remember this in your browser session. A refund for a change or cancellation is sent to the payment provider you paid with. We keep this information with your order for as long as we keep the order.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
			. '</p>'
			. '</div>';

		wp_add_privacy_policy_content( __( 'WpDevArt: Cancel & Edit Orders for WooCommerce', 'wpdevart-cancel-edit-orders-for-woocommerce' ), wp_kses_post( $content ) );
	}
}
