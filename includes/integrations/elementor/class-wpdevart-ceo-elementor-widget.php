<?php
/**
 * Elementor widget "Change or cancel order".
 *
 * Required inside elementor/widgets/register only. Renders through the same
 * renderer as the shortcode and the block.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Change or cancel order widget.
 */
class WPDEVART_CEO_Elementor_Widget extends \Elementor\Widget_Base {

	/**
	 * Widget name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'wpdevart-ceo-order-actions';
	}

	/**
	 * Widget title.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return __( 'Change or cancel order', 'wpdevart-cancel-edit-orders-for-woocommerce' );
	}

	/**
	 * Widget icon.
	 *
	 * @return string
	 */
	public function get_icon(): string {
		return 'eicon-edit';
	}

	/**
	 * Widget categories (WooCommerce's category when Elementor Pro adds it).
	 *
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( 'woocommerce-elements', 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return string[]
	 */
	public function get_keywords(): array {
		return array( 'cancel', 'change', 'edit', 'order', 'woocommerce' );
	}

	/**
	 * No inner wrapper element.
	 *
	 * @return bool
	 */
	public function has_widget_inner_wrapper(): bool {
		return false;
	}

	/**
	 * Never cached by Elementor's element cache (per customer and the time
	 * left changes).
	 *
	 * @return bool
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Storefront script.
	 *
	 * @return string[]
	 */
	public function get_script_depends(): array {
		return array( 'wpdevart-ceo-frontend' );
	}

	/**
	 * Storefront styles.
	 *
	 * @return string[]
	 */
	public function get_style_depends(): array {
		return array( 'wpdevart-ceo-frontend' );
	}

	/**
	 * Controls: order id (0 = the order of the page or the latest one).
	 */
	protected function register_controls(): void {
		$this->start_controls_section(
			'wpdevart_ceo_content',
			array(
				'label' => __( 'Change or cancel order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'order_id',
			array(
				'label'       => __( 'Order ID', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'        => \Elementor\Controls_Manager::NUMBER,
				'min'         => 0,
				'step'        => 1,
				'default'     => 0,
				'description' => __( 'Leave 0 to use the order of the page (thank-you and order pages, or a page whose link holds the order key), otherwise the customer\'s latest order that can still be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Render the box of the chosen or current order.
	 */
	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$settings = is_array( $settings ) ? $settings : array();
		$order_id = isset( $settings['order_id'] ) ? absint( $settings['order_id'] ) : 0;
		$html     = wpdevart_ceo()->frontend->render_actions( $order_id );

		if ( '' === $html ) {
			if ( WPDEVART_CEO_Elementor::is_editor() ) {
				echo '<div style="padding:12px;border:1px dashed currentColor;opacity:.7;text-align:center;">' . esc_html__( 'Change or cancel order: customers see the time left and the Change and Cancel buttons here for their own order, while it can still be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</div>';
			}

			return;
		}

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by WPDEVART_CEO_Frontend::render_actions().
	}
}
