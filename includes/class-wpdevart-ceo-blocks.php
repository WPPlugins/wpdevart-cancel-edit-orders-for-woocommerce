<?php
/**
 * The "Change or cancel order" block: a dynamic block for custom thank-you
 * pages, My Account templates and any other page. It shows the same box as
 * the order pages (time left, Change and Cancel buttons, a request waiting,
 * a difference to pay), only to the order's customer.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Block registration and rendering.
 */
class WPDEVART_CEO_Blocks {

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
	}

	/**
	 * Register the block (no build step: plain wp.element editor script).
	 */
	public function register() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'wpdevart-ceo-block-editor',
			WPDEVART_CEO_PLUGIN_URL . 'assets/js/wpdevart-ceo-block-editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			wpdevart_ceo_asset_version( 'assets/js/wpdevart-ceo-block-editor.js' ),
			true
		);

		wp_set_script_translations( 'wpdevart-ceo-block-editor', 'wpdevart-cancel-edit-orders-for-woocommerce', WPDEVART_CEO_PLUGIN_DIR . 'languages' );

		register_block_type(
			'wpdevart-ceo/order-actions',
			array(
				'api_version'     => 2,
				'title'           => __( 'Change or cancel order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'description'     => __( 'The time left and the Change and Cancel buttons, for the order on this page or the customer\'s latest order that can still be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'category'        => 'woocommerce',
				'icon'            => 'edit-page',
				'keywords'        => array( 'cancel', 'change', 'edit', 'order' ),
				'editor_script'   => 'wpdevart-ceo-block-editor',
				'supports'        => array(
					'html'    => false,
					'align'   => false,
					'spacing' => array( 'margin' => true ),
				),
				'attributes'      => array(
					'orderId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * The button labels of the settings for the editor preview
	 * (enqueue_block_editor_assets).
	 */
	public static function editor_data() {
		if ( ! wp_script_is( 'wpdevart-ceo-block-editor', 'registered' ) ) {
			return;
		}

		wp_localize_script(
			'wpdevart-ceo-block-editor',
			'wpdevartCeoBlock',
			array(
				'change' => wp_strip_all_tags( (string) wpdevart_ceo_get_option( 'label_change' ) ),
				'cancel' => wp_strip_all_tags( (string) wpdevart_ceo_get_option( 'label_cancel' ) ),
			)
		);
	}

	/**
	 * Render the block.
	 *
	 * @param array         $attributes Attributes.
	 * @param string        $content    Inner content (none).
	 * @param WP_Block|null $block      Block instance.
	 * @return string
	 */
	public function render( $attributes, $content = '', $block = null ) {
		unset( $content, $block );

		$order_id = isset( $attributes['orderId'] ) ? absint( $attributes['orderId'] ) : 0;
		$html     = wpdevart_ceo()->frontend->render_actions( $order_id );

		if ( '' === $html ) {
			return '';
		}

		$wrapper = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => 'wpdevart-ceo-block' ) ) : 'class="wpdevart-ceo-block"';

		return '<div ' . $wrapper . '>' . $html . '</div>';
	}
}
