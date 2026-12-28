<?php
/**
 * Block email template "Request received (to the customer)": the initial content of the email in
 * WooCommerce's block email editor.
 *
 * Override by copying to {theme}/woocommerce/emails/block/wpdevart-ceo-request-received.php.
 * Merchants edit the result in the email editor. The locked
 * woocommerce/email-content block holds ##WOO_CONTENT##, which WooCommerce
 * replaces with the plugin's part of the email (the changes, the button)
 * and the order details.
 *
 * @version 1.0.0
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.EmbeddedPhp.ContentBeforeOpen -- block markup is printed without blank lines.
// phpcs:disable Squiz.PHP.EmbeddedPhp.ContentAfterEnd -- block markup is printed without blank lines.
?>

<!-- wp:heading -->
<h2 class="wp-block-heading"><?php
/* translators: %s: order number. */
printf( esc_html__( 'We received your request for order #%s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '<!--[woocommerce/order-number]-->' );
?></h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p><?php
/* translators: %s: customer first name. */
printf( esc_html__( 'Hi %s,', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '<!--[woocommerce/customer-first-name]-->' );
?></p>
<!-- /wp:paragraph -->

<!-- wp:woocommerce/email-content {"lock":{"move":false,"remove":true}} -->
<div class="wp-block-woocommerce-email-content">##WOO_CONTENT##</div>
<!-- /wp:woocommerce/email-content -->
