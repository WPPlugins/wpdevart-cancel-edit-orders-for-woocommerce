<?php
/**
 * Elementor widget loader: registers the "Change or cancel order" widget on
 * Elementor's own hook, which fires only when Elementor is active. The widget
 * file is required inside the callback, where \Elementor\Widget_Base exists.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Guarded Elementor loader.
 */
class WPDEVART_CEO_Elementor {

	/**
	 * Hook in.
	 */
	public function __construct() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widgets' ) );
	}

	/**
	 * Register the widget (elementor/widgets/register, Elementor 3.5+).
	 *
	 * @param \Elementor\Widgets_Manager|mixed $widgets_manager Elementor's widgets manager.
	 */
	public static function register_widgets( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}

		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/integrations/elementor/class-wpdevart-ceo-elementor-widget.php';

		$widgets_manager->register( new WPDEVART_CEO_Elementor_Widget() );
	}

	/**
	 * Whether Elementor renders the current output for its editor.
	 *
	 * @return bool
	 */
	public static function is_editor() {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}

		$plugin = \Elementor\Plugin::$instance;

		if ( isset( $plugin->editor ) && is_object( $plugin->editor ) && method_exists( $plugin->editor, 'is_edit_mode' ) && $plugin->editor->is_edit_mode() ) {
			return true;
		}

		return isset( $plugin->preview ) && is_object( $plugin->preview ) && method_exists( $plugin->preview, 'is_preview_mode' ) && $plugin->preview->is_preview_mode();
	}
}
