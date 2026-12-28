<?php
/**
 * Custom settings controls: durations (a number and a unit) and messages.
 *
 * Each control renders through wpdevart_ceo_render_field_{type} and is
 * sanitized through wpdevart_ceo_sanitize_field_{type}, the settings
 * framework's extension points.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Custom field types of the settings screen.
 */
class WPDEVART_CEO_Settings_Fields {

	/**
	 * Constructor: hooks only (admin requests).
	 */
	public function __construct() {
		foreach ( self::types() as $type ) {
			add_action( 'wpdevart_ceo_render_field_' . $type, array( $this, 'render_' . $type ), 10, 3 );
		}
	}

	/**
	 * The custom field types.
	 *
	 * @return string[]
	 */
	private static function types() {
		return array( 'duration', 'message' );
	}

	/**
	 * Register the sanitizers on every request: settings can be stored from
	 * code anywhere (imports, the API, the premium add-on), not only from the
	 * settings screen. Called once by the core class.
	 */
	public static function register_sanitizers() {
		foreach ( self::types() as $type ) {
			if ( ! has_filter( 'wpdevart_ceo_sanitize_field_' . $type, array( __CLASS__, 'sanitize_' . $type ) ) ) {
				add_filter( 'wpdevart_ceo_sanitize_field_' . $type, array( __CLASS__, 'sanitize_' . $type ), 10, 3 );
			}
		}
	}

	/**
	 * Units of a duration.
	 *
	 * @return array Unit => label.
	 */
	public static function units() {
		return array(
			'minutes' => __( 'minutes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'hours'   => __( 'hours', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'days'    => __( 'days', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
	}

	/* Duration ------------------------------------------------------------ */

	/**
	 * A number and a unit: "60 minutes".
	 *
	 * @param array  $field Field.
	 * @param mixed  $value Value.
	 * @param string $name  Input name.
	 */
	public function render_duration( $field, $value, $name ) {
		$value = is_array( $value ) ? $value : array();
		$id    = 'wpdevart-ceo-field-' . $field['id'];
		$num   = isset( $value['value'] ) ? absint( $value['value'] ) : 60;
		$unit  = isset( $value['unit'] ) ? (string) $value['unit'] : 'minutes';

		echo '<span class="wpdevart-ceo-a-duration">';
		echo '<input type="number" min="1" max="43200" step="1" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '[value]" value="' . esc_attr( (string) $num ) . '" />';
		echo '<label class="screen-reader-text" for="' . esc_attr( $id . '-unit' ) . '">' . esc_html__( 'Unit', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . '</label>';
		echo '<select id="' . esc_attr( $id . '-unit' ) . '" name="' . esc_attr( $name ) . '[unit]">';

		foreach ( self::units() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $unit, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
		echo '</span>';
	}

	/**
	 * Sanitize a duration: a positive whole number and a known unit, kept
	 * between 5 minutes and 30 days.
	 *
	 * @param mixed $sanitized Default.
	 * @param mixed $value     Raw value.
	 * @param array $field     Field.
	 * @return array
	 */
	public static function sanitize_duration( $sanitized, $value, $field ) {
		unset( $field );

		$units = self::units();
		$unit  = is_array( $value ) && isset( $value['unit'] ) && is_string( $value['unit'] ) && isset( $units[ $value['unit'] ] ) ? $value['unit'] : 'minutes';
		$num   = is_array( $value ) && isset( $value['value'] ) && is_scalar( $value['value'] ) ? absint( $value['value'] ) : 0;

		if ( $num < 1 ) {
			return is_array( $sanitized ) ? $sanitized : array(
				'value' => 60,
				'unit'  => 'minutes',
			);
		}

		$limits = array(
			'minutes' => array( 5, 43200 ),
			'hours'   => array( 1, 720 ),
			'days'    => array( 1, 30 ),
		);

		return array(
			'value' => min( $limits[ $unit ][1], max( $limits[ $unit ][0], $num ) ),
			'unit'  => $unit,
		);
	}

	/* Messages ------------------------------------------------------------ */

	/**
	 * A message input.
	 *
	 * @param array  $field Field.
	 * @param mixed  $value Value.
	 * @param string $name  Input name.
	 */
	public function render_message( $field, $value, $name ) {
		echo '<input type="text" class="wpdevart-ceo-a-message" id="' . esc_attr( 'wpdevart-ceo-field-' . $field['id'] ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" data-message="' . esc_attr( $field['id'] ) . '" />';
	}

	/**
	 * Sanitize a message: bold, italics and links only; an empty message
	 * falls back to the default.
	 *
	 * @param mixed $sanitized Default.
	 * @param mixed $value     Raw value.
	 * @param array $field     Field.
	 * @return string
	 */
	public static function sanitize_message( $sanitized, $value, $field ) {
		$value = is_scalar( $value ) ? trim( wp_kses( (string) $value, wpdevart_ceo_kses_message() ) ) : '';

		// Placeholders and angle brackets belong in the text, never inside a
		// link's attributes: such an attribute is dropped.
		$value = (string) preg_replace_callback(
			'/\s(href|target|rel)\s*=\s*("[^"]*"|\'[^\']*\')/i',
			function ( $match ) {
				return preg_match( '/[{}<>]|&lt;|&gt;|&#0*60;|&#0*62;/i', $match[2] ) ? '' : $match[0];
			},
			$value
		);

		if ( '' === $value ) {
			return empty( $field['allow_empty'] ) ? $sanitized : '';
		}

		return $value;
	}
}
