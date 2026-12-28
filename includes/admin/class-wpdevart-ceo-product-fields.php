<?php
/**
 * Product switches on the product edit screen (Advanced tab): "No changes"
 * and "No cancellation". Variations follow their parent product.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product data fields (admin requests only).
 */
class WPDEVART_CEO_Product_Fields {

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'woocommerce_product_options_advanced', array( $this, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
	}

	/**
	 * The two switches.
	 */
	public function render() {
		global $product_object;

		if ( ! $product_object instanceof WC_Product ) {
			return;
		}

		echo '<div class="options_group wpdevart-ceo-product-fields">';

		woocommerce_wp_checkbox(
			array(
				'id'          => '_wpdevart_ceo_no_change',
				'value'       => 'yes' === $product_object->get_meta( '_wpdevart_ceo_no_change' ) ? 'yes' : 'no',
				'label'       => __( 'No changes after ordering', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'description' => __( 'Customers cannot swap this product or change its quantity in a placed order (made to order, personalised).', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => '_wpdevart_ceo_no_cancel',
				'value'       => 'yes' === $product_object->get_meta( '_wpdevart_ceo_no_cancel' ) ? 'yes' : 'no',
				'label'       => __( 'No cancellation', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'description' => __( 'Orders with this product cannot be cancelled online (final sale).', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			)
		);

		echo '</div>';
	}

	/**
	 * Save the switches (WooCommerce has checked the nonce and capability).
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public function save( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product save nonce before this hook.
		foreach ( array( '_wpdevart_ceo_no_change', '_wpdevart_ceo_no_cancel' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && 'yes' === sanitize_key( wp_unslash( $_POST[ $key ] ) ) ) {
				$product->update_meta_data( $key, 'yes' );
			} else {
				$product->delete_meta_data( $key );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
