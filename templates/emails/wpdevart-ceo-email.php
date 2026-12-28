<?php
/**
 * HTML body of the plugin's emails: intro, the list of changes, a message,
 * a button and a note, then WooCommerce's order details.
 *
 * Override by copying to yourtheme/woocommerce/emails/wpdevart-ceo-email.php.
 *
 * @package WPDEVART_CEO
 *
 * @var WC_Order $order              Order.
 * @var string   $email_heading      Heading.
 * @var string   $additional_content Additional content of the settings.
 * @var bool     $sent_to_admin      Whether the email goes to the store.
 * @var bool     $plain_text         Plain text.
 * @var WC_Email $email              Email.
 * @var array    $body               intro, lines, message (title, text), button (url, label), note.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email template hooks.

/** This action is documented in woocommerce/templates/emails/customer-processing-order.php. */
do_action( 'woocommerce_email_header', $email_heading, $email );

if ( ! $sent_to_admin && $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) : ?>
	<p>
		<?php
		/* translators: %s: customer first name. */
		printf( esc_html__( 'Hi %s,', 'wpdevart-cancel-edit-orders-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) );
		?>
	</p>
<?php endif; ?>

<?php
wpdevart_ceo_get_template(
	'emails/email-body.php',
	array(
		'body'       => $body,
		'plain_text' => false,
	)
);

if ( $order instanceof WC_Order ) {
	/** This action is documented in woocommerce/templates/emails/customer-processing-order.php. */
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

	/** This action is documented in woocommerce/templates/emails/customer-processing-order.php. */
	do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

	/** This action is documented in woocommerce/templates/emails/customer-processing-order.php. */
	do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );
}

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

/** This action is documented in woocommerce/templates/emails/customer-processing-order.php. */
do_action( 'woocommerce_email_footer', $email );
