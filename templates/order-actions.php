<?php
/**
 * Under the order details (My Account order page and the thank-you page),
 * and wherever the "Change or cancel order" block, shortcode or Elementor
 * widget is placed: the time left and the Change / Cancel buttons, a request
 * waiting for the store, or a difference to pay.
 *
 * Override by copying to yourtheme/wpdevart-cancel-edit-orders-for-woocommerce/order-actions.php.
 *
 * @package WPDEVART_CEO
 *
 * @var array $args order (WC_Order), state, url, can_act, pay_links, time_left.
 */

defined( 'ABSPATH' ) || exit;

$wpdevart_ceo_order  = $args['order'];
$wpdevart_ceo_state  = $args['state'];
$wpdevart_ceo_button = 'button' . WPDEVART_CEO_Frontend::button_class(); // The theme's button style on block themes.
?>
<section class="wpdevart-ceo-box" aria-label="<?php esc_attr_e( 'Change or cancel this order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
	<?php if ( 'request' === $wpdevart_ceo_state['state'] ) : ?>
		<p class="wpdevart-ceo-box__text">
			<?php
			echo esc_html(
				isset( $wpdevart_ceo_state['request']['type'] ) && 'cancel' === $wpdevart_ceo_state['request']['type']
					? __( 'Your request to cancel this order is waiting for the store.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
					: __( 'Your change request is waiting for the store.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
			);
			?>
			<a href="<?php echo esc_url( $args['url'] ); ?>"><?php esc_html_e( 'View or withdraw it', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></a>
		</p>
	<?php endif; ?>

	<?php foreach ( $args['pay_links'] as $wpdevart_ceo_link ) : ?>
		<p class="wpdevart-ceo-box__text wpdevart-ceo-box__pay">
			<?php echo WPDEVART_CEO_Frontend::message( 'msg_pay', $wpdevart_ceo_order, array( '{amount}' => $wpdevart_ceo_link['amount'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and wp_kses(). ?>
			<a class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-pay" href="<?php echo esc_url( $wpdevart_ceo_link['url'] ); ?>">
				<?php
				/* translators: %s: amount. */
				echo esc_html( sprintf( __( 'Pay %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_link['amount'] ) );
				?>
			</a>
		</p>
	<?php endforeach; ?>

	<?php if ( $args['can_act'] ) : ?>
		<?php if ( ! empty( $wpdevart_ceo_state['cancel_until_release'] ) ) : ?>
			<p class="wpdevart-ceo-box__text wpdevart-ceo-box__time">
				<span class="wpdevart-ceo-box__icon" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'clock' ), wpdevart_ceo_kses_icon() ); ?></span>
				<span class="wpdevart-ceo-box__message"><?php echo esc_html( WPDEVART_CEO_Own_Plugins::release_message( $wpdevart_ceo_state ) ); ?></span>
			</p>
		<?php elseif ( wpdevart_ceo_is_enabled( 'show_countdown' ) && $args['time_left'] > 0 ) : ?>
			<p class="wpdevart-ceo-box__text wpdevart-ceo-box__time" data-wpdevart-ceo-left="<?php echo esc_attr( (string) $args['time_left'] ); ?>" data-wpdevart-ceo-end="<?php echo esc_attr( WPDEVART_CEO_Frontend::countdown_end( $wpdevart_ceo_state ) ); ?>" data-wpdevart-ceo-closed="<?php echo esc_attr( wp_strip_all_tags( WPDEVART_CEO_Frontend::message( 'msg_closed', $wpdevart_ceo_order ) ) ); ?>">
				<span class="wpdevart-ceo-box__icon" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'clock' ), wpdevart_ceo_kses_icon() ); ?></span>
				<span class="wpdevart-ceo-box__message"><?php echo WPDEVART_CEO_Frontend::message( 'msg_window', $wpdevart_ceo_order, array(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and wp_kses(). ?></span>
			</p>
		<?php endif; ?>
		<p class="wpdevart-ceo-box__buttons">
			<?php if ( $wpdevart_ceo_state['can_edit_items'] || $wpdevart_ceo_state['can_cancel_items'] || $wpdevart_ceo_state['can_edit_shipping'] || $wpdevart_ceo_state['can_edit_billing'] || $wpdevart_ceo_state['can_edit_note'] ) : ?>
				<a class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-button wpdevart-ceo-button--change" href="<?php echo esc_url( $args['url'] ); ?>"><?php echo esc_html( wpdevart_ceo_get_option( 'label_change' ) ); ?></a>
			<?php endif; ?>
			<?php if ( $wpdevart_ceo_state['can_cancel'] ) : ?>
				<a class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-button wpdevart-ceo-button--cancel" href="<?php echo esc_url( $args['url'] . '#wpdevart-ceo-cancel' ); ?>"><?php echo esc_html( wpdevart_ceo_get_option( 'label_cancel' ) ); ?></a>
			<?php endif; ?>
		</p>
	<?php endif; ?>
</section>
