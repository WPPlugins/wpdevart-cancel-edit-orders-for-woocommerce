<?php
/**
 * Plain-text body of the plugin's emails.
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/wpdevart-ceo-email.php.
 *
 * @package WPDEVART_CEO
 *
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Additional content of the settings.
 * @var bool     $sent_to_admin      Whether the email goes to the store.
 * @var bool     $plain_text         Plain text.
 * @var WC_Email $email              Email.
 * @var array    $body               intro, lines, message, button, note.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email template hooks.

// Plain text is not HTML: wpdevart_ceo_plain_text() keeps apostrophes ("Hi O'Brien"),
// which an esc_html() entity would lose in WooCommerce's plain-text clean-up.
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo wpdevart_ceo_plain_text( $email_heading ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email, nothing is HTML.
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( ! $sent_to_admin && $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) {
	/* translators: %s: customer first name. */
	echo wpdevart_ceo_plain_text( sprintf( __( 'Hi %s,', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_billing_first_name() ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email, nothing is HTML.
}

wpdevart_ceo_get_template(
	'emails/email-body.php',
	array(
		'body'       => $body,
		'plain_text' => true,
	)
);

if ( $order instanceof WC_Order ) {
	echo "\n----------------------------------------\n\n";

	/** This action is documented in woocommerce/templates/emails/plain/customer-processing-order.php. */
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

	echo "\n----------------------------------------\n\n";

	/** This action is documented in woocommerce/templates/emails/plain/customer-processing-order.php. */
	do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

	/** This action is documented in woocommerce/templates/emails/plain/customer-processing-order.php. */
	do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
