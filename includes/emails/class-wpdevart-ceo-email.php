<?php
/**
 * Base of the plugin's emails: standard WooCommerce emails (subject, heading,
 * extra content, on/off and HTML or plain text under WooCommerce › Settings ›
 * Emails), with a body each email builds from what happened: an intro, a list
 * of changes, a message and a button. The order details table follows, as in
 * WooCommerce's own order emails.
 *
 * Loaded on woocommerce_email_classes only (WC_Email must exist).
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared email behaviour.
 */
abstract class WPDEVART_CEO_Email extends WC_Email {

	/**
	 * What happened (set by trigger()).
	 *
	 * @var array
	 */
	public $context = array();

	/**
	 * Block email template (declared here too: WC_Email has it only since
	 * WooCommerce 10.8, and PHP 8.2 warns about undeclared properties).
	 *
	 * @var string
	 */
	public $template_block = '';

	/**
	 * Email group on WooCommerce › Settings › Emails (declared here too:
	 * older WC_Email versions do not have it).
	 *
	 * @var string
	 */
	public $email_group = '';

	/**
	 * Set up the shared properties, then WooCommerce's.
	 */
	public function __construct() {
		$this->template_html  = 'emails/wpdevart-ceo-email.php';
		$this->template_plain = 'emails/plain/wpdevart-ceo-email.php';
		$this->template_block = 'emails/block/' . str_replace( '_', '-', $this->id ) . '.php';
		$this->template_base  = WPDEVART_CEO_PLUGIN_DIR . 'templates/';
		$this->email_group    = 'order-changes';
		$this->placeholders   = array(
			'{order_number}' => '',
			'{order_date}'   => '',
		);

		parent::__construct();

		if ( ! $this->customer_email ) {
			$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
		}
	}

	/**
	 * Send the email for an order.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $context What happened.
	 */
	public function trigger( $order, $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->setup_locale();

		$this->object  = $order;
		$this->context = is_array( $context ) ? $context : array();

		if ( $this->customer_email ) {
			$this->recipient = $order->get_billing_email();
		}

		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();
	}

	/**
	 * The body: intro, lines (a list of changes), message (title, text),
	 * button (url, label) and a note under it.
	 *
	 * @return array
	 */
	abstract public function body();

	/**
	 * A context value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	protected function ctx( $key, $default = '' ) {
		return isset( $this->context[ $key ] ) ? $this->context[ $key ] : $default;
	}

	/**
	 * The list of changes: the summary lines, and a changed address written
	 * now, in the email's language (body() runs after setup_locale()).
	 *
	 * @return string[]
	 */
	protected function summary() {
		$lines   = (array) $this->ctx( 'summary', array() );
		$address = $this->ctx( 'address_change', array() );

		if ( is_array( $address ) && ! empty( $address['fields'] ) && function_exists( 'WC' ) ) {
			$label = isset( $address['type'] ) && 'billing' === $address['type'] ? __( 'Billing address', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Shipping address', 'wpdevart-cancel-edit-orders-for-woocommerce' );

			/* translators: 1: "Shipping address" or "Billing address", 2: new address. */
			$lines[] = sprintf( __( '%1$s: %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $label, WC()->countries->get_formatted_address( (array) $address['fields'], ', ' ) );
		}

		return $lines;
	}

	/**
	 * An amount in the order's currency, as plain text.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	protected function money( $amount ) {
		return $this->object instanceof WC_Order ? WPDEVART_CEO_Changes::money( $this->object, (float) $amount ) : html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Arguments of the templates.
	 *
	 * @param bool $plain_text Plain text.
	 * @return array
	 */
	public function template_args( $plain_text = false ) {
		$body = $this->object instanceof WC_Order ? $this->body() : array();

		if ( $this->object instanceof WC_Order ) {
			/**
			 * Filter the body of the plugin's emails (written in the email's
			 * language).
			 *
			 * @since API level 2.
			 *
			 * @param array    $body    intro, lines, message, button, note.
			 * @param WC_Email $email   The email (its id says which one).
			 * @param WC_Order $order   Order.
			 * @param array    $context What happened (refund, manual, credit...).
			 */
			$filtered = apply_filters( 'wpdevart_ceo_email_body', $body, $this, $this->object, $this->context );
			$body     = is_array( $filtered ) ? $filtered : $body;
		}

		return array(
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => ! $this->customer_email,
			'plain_text'         => $plain_text,
			'email'              => $this,
			'body'               => wp_parse_args(
				$body,
				array(
					'intro'   => '',
					'lines'   => array(),
					'message' => array(),
					'button'  => array(),
					'note'    => '',
				)
			),
		);
	}

	/**
	 * HTML content.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain-text content.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Settings fields: WooCommerce's, plus a recipient for store emails.
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		if ( ! $this->customer_email ) {
			$this->form_fields = array_merge(
				array_slice( $this->form_fields, 0, 1, true ),
				array(
					'recipient' => array(
						'title'       => __( 'Recipient(s)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'type'        => 'text',
						/* translators: %s: admin email address. */
						'description' => sprintf( __( 'Enter recipients (comma separated) for this email. Defaults to %s.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '<code>' . esc_attr( get_option( 'admin_email' ) ) . '</code>' ),
						'placeholder' => '',
						'default'     => '',
						'desc_tip'    => true,
					),
				),
				array_slice( $this->form_fields, 1, null, true )
			);
		}
	}
}
