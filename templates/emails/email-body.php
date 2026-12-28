<?php
/**
 * The plugin's part of an email (HTML or plain text): intro, the list of
 * changes, a message, a button and a note. Shared by the classic templates
 * and the block email editor.
 *
 * Override by copying to yourtheme/wpdevart-cancel-edit-orders-for-woocommerce/emails/email-body.php.
 *
 * @package WPDEVART_CEO
 *
 * @var array $args body (intro, lines, message, button, note), plain_text.
 */

defined( 'ABSPATH' ) || exit;

$wpdevart_ceo_body = $args['body'];

// Plain text is not HTML: wpdevart_ceo_plain_text() strips the tags and keeps
// apostrophes, which an esc_html() entity would lose in WooCommerce's
// plain-text clean-up.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email, nothing is HTML.
if ( ! empty( $args['plain_text'] ) ) {
	if ( '' !== (string) $wpdevart_ceo_body['intro'] ) {
		echo wpdevart_ceo_plain_text( $wpdevart_ceo_body['intro'] ) . "\n\n";
	}

	foreach ( (array) $wpdevart_ceo_body['lines'] as $wpdevart_ceo_line ) {
		echo '- ' . wpdevart_ceo_plain_text( $wpdevart_ceo_line ) . "\n";
	}

	if ( $wpdevart_ceo_body['lines'] ) {
		echo "\n";
	}

	if ( ! empty( $wpdevart_ceo_body['message'] ) ) {
		echo wpdevart_ceo_plain_text( $wpdevart_ceo_body['message'][0] ) . ":\n" . wpdevart_ceo_plain_text( $wpdevart_ceo_body['message'][1] ) . "\n\n";
	}

	if ( ! empty( $wpdevart_ceo_body['button'] ) ) {
		echo wpdevart_ceo_plain_text( $wpdevart_ceo_body['button']['label'] ) . ': ' . esc_url_raw( $wpdevart_ceo_body['button']['url'] ) . "\n\n";
	}

	if ( '' !== (string) $wpdevart_ceo_body['note'] ) {
		echo wpdevart_ceo_plain_text( $wpdevart_ceo_body['note'] ) . "\n\n";
	}

	return;
}
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
?>
<?php if ( '' !== (string) $wpdevart_ceo_body['intro'] ) : ?>
	<p><?php echo esc_html( $wpdevart_ceo_body['intro'] ); ?></p>
<?php endif; ?>

<?php if ( $wpdevart_ceo_body['lines'] ) : ?>
	<ul style="margin: 0 0 16px; padding-left: 20px;">
		<?php foreach ( (array) $wpdevart_ceo_body['lines'] as $wpdevart_ceo_line ) : ?>
			<li><?php echo esc_html( $wpdevart_ceo_line ); ?></li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>

<?php if ( ! empty( $wpdevart_ceo_body['message'] ) ) : ?>
	<h2><?php echo esc_html( $wpdevart_ceo_body['message'][0] ); ?></h2>
	<blockquote style="margin: 0 0 16px; padding: 8px 12px; border-left: 3px solid #e5e5e5;"><?php echo wp_kses_post( wpautop( esc_html( $wpdevart_ceo_body['message'][1] ) ) ); ?></blockquote>
<?php endif; ?>

<?php if ( ! empty( $wpdevart_ceo_body['button'] ) ) : ?>
	<p style="margin: 0 0 16px;">
		<a href="<?php echo esc_url( $wpdevart_ceo_body['button']['url'] ); ?>" style="display: inline-block; padding: 10px 18px; border-radius: 4px; background: #2271b1; color: #ffffff; font-weight: bold; text-decoration: none;"><?php echo esc_html( $wpdevart_ceo_body['button']['label'] ); ?></a>
	</p>
<?php endif; ?>

<?php if ( '' !== (string) $wpdevart_ceo_body['note'] ) : ?>
	<p><?php echo esc_html( $wpdevart_ceo_body['note'] ); ?></p>
<?php endif; ?>
