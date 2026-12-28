<?php
/**
 * The plugin's emails: registration with WooCommerce, the moments they are
 * sent, and their part in WooCommerce's block email editor.
 *
 * A cancellation made through the plugin sends the plugin's "Order cancelled"
 * email to the customer (WooCommerce's own one is off by default, and is
 * skipped for these orders so it never comes twice). The store gets
 * WooCommerce's "Cancelled order" email, with the reason added.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Email registrar.
 */
class WPDEVART_CEO_Emails {

	/**
	 * Email classes keyed by id.
	 *
	 * @return array Id => class name.
	 */
	public static function classes() {
		return array(
			'wpdevart_ceo_order_changed'       => 'WPDEVART_CEO_Email_Order_Changed',
			'wpdevart_ceo_order_cancelled'     => 'WPDEVART_CEO_Email_Order_Cancelled',
			'wpdevart_ceo_request_received'    => 'WPDEVART_CEO_Email_Request_Received',
			'wpdevart_ceo_request_declined'    => 'WPDEVART_CEO_Email_Request_Declined',
			'wpdevart_ceo_admin_order_changed' => 'WPDEVART_CEO_Email_Admin_Order_Changed',
			'wpdevart_ceo_admin_new_request'   => 'WPDEVART_CEO_Email_Admin_New_Request',
			'wpdevart_ceo_admin_manual_refund' => 'WPDEVART_CEO_Email_Admin_Manual_Refund',
		);
	}

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_filter( 'woocommerce_email_classes', array( $this, 'register' ) );

		// Block email editor.
		add_filter( 'woocommerce_transactional_emails_for_block_editor', array( $this, 'block_ids' ) );
		add_action( 'woocommerce_email_general_block_content', array( $this, 'block_content' ), 10, 3 );

		// Sample content in the preview under WooCommerce › Settings › Emails.
		add_filter( 'woocommerce_prepare_email_for_preview', array( $this, 'preview' ) );

		// When to send.
		add_action( 'wpdevart_ceo_order_cancelled', array( $this, 'order_cancelled' ), 10, 3 );
		add_action( 'wpdevart_ceo_items_changed', array( $this, 'items_changed' ), 10, 3 );
		add_action( 'wpdevart_ceo_paid_change_applied', array( $this, 'paid_change' ), 10, 3 );
		add_action( 'wpdevart_ceo_address_changed', array( $this, 'address_changed' ), 10, 3 );
		add_action( 'wpdevart_ceo_note_changed', array( $this, 'note_changed' ), 10, 3 );
		add_action( 'wpdevart_ceo_request_created', array( $this, 'request_created' ), 10, 2 );
		add_action( 'wpdevart_ceo_request_closed', array( $this, 'request_closed' ), 10, 4 );
		add_action( 'wpdevart_ceo_request_approved', array( $this, 'request_approved' ), 10, 3 );
		add_action( 'wpdevart_ceo_manual_refund_needed', array( $this, 'manual_refund' ), 10, 3 );

		// WooCommerce's Cancelled emails for the plugin's cancellations.
		add_filter( 'woocommerce_email_enabled_customer_cancelled_order', array( $this, 'skip_core_cancelled' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'forget_cancelled' ), 10, 4 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'store_note' ), 5, 4 );
	}

	/**
	 * Register the email classes with WooCommerce.
	 *
	 * @param array $emails Email objects keyed by class name.
	 * @return array
	 */
	public function register( $emails ) {
		require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/emails/class-wpdevart-ceo-email.php';

		foreach ( self::classes() as $class ) {
			$file = 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';

			require_once WPDEVART_CEO_PLUGIN_DIR . 'includes/emails/' . $file;

			$emails[ $class ] = new $class();
		}

		return $emails;
	}

	/**
	 * Send one of the plugin's emails.
	 *
	 * @param string   $class   Email class.
	 * @param WC_Order $order   Order.
	 * @param array    $context What happened.
	 */
	private function send( $class, WC_Order $order, array $context ) {
		$mailer = function_exists( 'WC' ) ? WC()->mailer() : null;
		$emails = $mailer ? $mailer->get_emails() : array();

		if ( isset( $emails[ $class ] ) && $emails[ $class ] instanceof WPDEVART_CEO_Email ) {
			$emails[ $class ]->trigger( $order, $context );
		}
	}

	/**
	 * Whether one of the plugin's emails is switched on.
	 *
	 * @param string $class Email class.
	 * @return bool
	 */
	private function enabled( $class ) {
		return self::is_enabled( $class );
	}

	/**
	 * Whether one of the plugin's emails is switched on (for other classes:
	 * WooCommerce's own email it replaces stays on when it is off).
	 *
	 * @param string $class Email class.
	 * @return bool
	 */
	public static function is_enabled( $class ) {
		$emails = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();

		return isset( $emails[ $class ] ) && $emails[ $class ] instanceof WC_Email && 'yes' === $emails[ $class ]->enabled;
	}

	/**
	 * Order cancelled through the plugin: the customer gets the confirmation
	 * with the refund.
	 *
	 * @param WC_Order $order  Order (cancelled).
	 * @param array    $result refund, manual, authorized, unpaid.
	 * @param array    $args   reason, comment, actor, approve, request, by_hand.
	 */
	public function order_cancelled( $order, $result, $args ) {
		$this->send(
			'WPDEVART_CEO_Email_Order_Cancelled',
			$order,
			array(
				'refund'     => isset( $result['refund'] ) ? (float) $result['refund'] : 0,
				'manual'     => ! empty( $result['manual'] ),
				'authorized' => ! empty( $result['authorized'] ),
				// Store credit given in place of a refund (premium add-on).
				'credit'     => isset( $result['credit'] ) && is_array( $result['credit'] ) ? $result['credit'] : array(),
				'reason'     => isset( $args['reason'] ) ? (string) $args['reason'] : '',
				'actor'      => isset( $args['actor'] ) ? (string) $args['actor'] : 'customer',
				// Only a request the customer made was "approved": the store's
				// own "Cancel and refund" also cancels with approve.
				'approved'   => ! empty( $args['request'] ) && empty( $args['by_hand'] ),
			)
		);
	}

	/**
	 * WooCommerce's "Cancelled order" email to the customer is skipped for an
	 * order the plugin cancelled, when the plugin's own email is on. With
	 * WooCommerce's "Deferred emails" it is sent in a later request, so the
	 * order's own marker counts, not only the cancellation running now.
	 *
	 * @param bool          $enabled Whether the email is on.
	 * @param WC_Order|null $order   Order.
	 * @return bool
	 */
	public function skip_core_cancelled( $enabled, $order = null ) {
		if ( $enabled && $order instanceof WC_Order && WPDEVART_CEO_Changes::cancelled_by_plugin( $order ) && $this->enabled( 'WPDEVART_CEO_Email_Order_Cancelled' ) ) {
			return false;
		}

		return $enabled;
	}

	/**
	 * An order the plugin cancelled was reopened (by hand): it is no longer
	 * the plugin's cancellation, so a later one gets WooCommerce's emails as
	 * usual.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 */
	public function forget_cancelled( $order_id, $from, $to, $order = null ) {
		if ( 'cancelled' !== $from || 'cancelled' === $to ) {
			return;
		}

		$order = $order instanceof WC_Order ? $order : WPDEVART_CEO_Order::get( absint( $order_id ) );

		if ( $order && $order->meta_exists( WPDEVART_CEO_Order::META_CANCELLED ) ) {
			$order->delete_meta_data( WPDEVART_CEO_Order::META_CANCELLED );
			$order->save_meta_data();
		}
	}

	/**
	 * A line in WooCommerce's store emails: the customer's reason in
	 * "Cancelled order", and in "New order" of a difference order, which
	 * order it belongs to.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the store.
	 * @param bool     $plain_text    Plain text.
	 * @param WC_Email $email         Email.
	 */
	public function store_note( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! $email instanceof WC_Email || ! $order instanceof WC_Order ) {
			return;
		}

		$text = '';

		if ( 'cancelled_order' === $email->id ) {
			$reason = (string) $order->get_meta( '_wpdevart_ceo_cancel_reason' );

			if ( '' !== $reason ) {
				/* translators: %s: cancellation reason. */
				$text = sprintf( __( 'Cancellation reason: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $reason );
			}
		} elseif ( 'new_order' === $email->id && WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			$parent = wc_get_order( (int) $order->get_meta( WPDEVART_CEO_Order::META_PARENT ) );

			if ( $parent ) {
				/* translators: %s: number of the changed order. */
				$text = sprintf( __( 'This order pays for a change to order #%s. Its items go out with that order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $parent->get_order_number() );
			}
		}

		if ( '' === $text ) {
			return;
		}

		if ( $plain_text ) {
			// Plain text is not HTML: an escaped apostrophe (&#039;) would be
			// dropped by WooCommerce's plain-text clean-up.
			echo wpdevart_ceo_plain_text( $text ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email, nothing is HTML.
		} else {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
	}

	/**
	 * Items changed: the customer is told (with the pay button when a
	 * difference is due), and the store when the customer did it.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $result Result of the change.
	 * @param array    $plan   The plan.
	 */
	public function items_changed( $order, $result, $plan ) {
		$child   = isset( $result['child'] ) && $result['child'] instanceof WC_Order ? $result['child'] : null;
		$context = array(
			'summary'      => isset( $result['summary'] ) ? (array) $result['summary'] : array(),
			'refund'       => isset( $result['refund'] ) ? (float) $result['refund'] : 0,
			'manual'       => ! empty( $result['manual'] ),
			'pay_url'      => $child ? $child->get_checkout_payment_url() : '',
			'pay_amount'   => $child ? (float) $child->get_total() : 0,
			'pending_only' => $child && empty( $plan['refund_lines'] ) && empty( $plan['immediate_swaps'] ) && empty( $plan['unpaid'] ),
		);

		$this->send( 'WPDEVART_CEO_Email_Order_Changed', $order, $context );

		if ( isset( $result['actor'] ) && 'customer' === $result['actor'] ) {
			$this->send( 'WPDEVART_CEO_Email_Admin_Order_Changed', $order, $context );
		}
	}

	/**
	 * A difference was paid: the customer is told the change is made.
	 *
	 * @param WC_Order $parent Changed order.
	 * @param WC_Order $child  Difference order.
	 * @param string[] $done   What changed.
	 */
	public function paid_change( $parent, $child, $done ) {
		$this->send( 'WPDEVART_CEO_Email_Order_Changed', $parent, array( 'summary' => (array) $done ) );
	}

	/**
	 * An address changed. The line is written by the email itself, in the
	 * email's language (the store may approve in another admin language).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  type, fields, old, changed; settled (what an add-on settled: refund, manual, summary).
	 * @param string   $actor customer|admin|system.
	 */
	public function address_changed( $order, $plan, $actor ) {
		$settled = isset( $plan['settled'] ) && is_array( $plan['settled'] ) ? $plan['settled'] : array();
		$context = array(
			'summary'        => isset( $settled['summary'] ) ? array_map( 'strval', (array) $settled['summary'] ) : array(),
			'address_change' => array(
				'type'   => isset( $plan['type'] ) && 'billing' === $plan['type'] ? 'billing' : 'shipping',
				'fields' => isset( $plan['fields'] ) ? (array) $plan['fields'] : array(),
			),
			// A refund made with the change (new shipping and tax): this
			// email tells the customer, WooCommerce's refund email stays off.
			'refund'         => isset( $settled['refund'] ) ? (float) $settled['refund'] : 0,
			'manual'         => ! empty( $settled['manual'] ),
			// The part paid back by hand when an add-on refunds from several
			// orders (null = all of it when manual).
			'by_hand'        => isset( $settled['by_hand'] ) ? (float) $settled['by_hand'] : null,
		);

		$this->send( 'WPDEVART_CEO_Email_Order_Changed', $order, $context );

		if ( 'customer' === $actor ) {
			$this->send( 'WPDEVART_CEO_Email_Admin_Order_Changed', $order, $context );
		}
	}

	/**
	 * The order note changed: the store needs to know (delivery instructions).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  New note.
	 * @param string   $actor customer|admin.
	 */
	public function note_changed( $order, $note, $actor ) {
		if ( 'customer' === $actor ) {
			/* translators: %s: new order note. */
			$this->send( 'WPDEVART_CEO_Email_Admin_Order_Changed', $order, array( 'summary' => array( sprintf( __( 'Order note: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $note ) ) ) );
		}
	}

	/**
	 * A request was created: the customer and the store are told.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $request The request.
	 */
	public function request_created( $order, $request ) {
		$data    = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();
		$context = array(
			'type'    => isset( $request['type'] ) ? $request['type'] : 'cancel',
			'reason'  => isset( $data['reason'] ) ? $data['reason'] : '',
			'comment' => isset( $data['comment'] ) ? $data['comment'] : '',
			'address' => isset( $data['fields'] ) ? WC()->countries->get_formatted_address( (array) $data['fields'], ', ' ) : '',
			'text'    => isset( $data['text'] ) ? (string) $data['text'] : '',
		);

		$this->send( 'WPDEVART_CEO_Email_Request_Received', $order, $context );
		$this->send( 'WPDEVART_CEO_Email_Admin_New_Request', $order, $context );
	}

	/**
	 * The store approved a request in the customer's own words: it made the
	 * change itself, so the customer is told with their request.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $request The request.
	 * @param array    $result  Result.
	 */
	public function request_approved( $order, $request, $result ) {
		$text = isset( $request['data']['text'] ) ? (string) $request['data']['text'] : '';

		if ( '' !== $text && $order instanceof WC_Order ) {
			/* translators: %s: the customer's request, in their words. */
			$this->send( 'WPDEVART_CEO_Email_Order_Changed', $order, array( 'summary' => array( sprintf( __( 'Your request: %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $text ) ) ) );
		}
	}

	/**
	 * The store declined a request: the customer gets the message.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $request The request.
	 * @param string   $message Message to the customer.
	 * @param string   $actor   admin|customer.
	 */
	public function request_closed( $order, $request, $message, $actor ) {
		if ( 'admin' !== $actor ) {
			return;
		}

		$this->send(
			'WPDEVART_CEO_Email_Request_Declined',
			$order,
			array(
				'type'    => isset( $request['type'] ) ? $request['type'] : 'cancel',
				'message' => (string) $message,
				'text'    => isset( $request['data']['text'] ) ? (string) $request['data']['text'] : '',
			)
		);
	}

	/**
	 * A refund must be paid back by hand.
	 *
	 * @param WC_Order $order  Order.
	 * @param float    $amount Amount.
	 * @param string   $error  Gateway message.
	 */
	public function manual_refund( $order, $amount, $error ) {
		$this->send(
			'WPDEVART_CEO_Email_Admin_Manual_Refund',
			$order,
			array(
				'amount' => (float) $amount,
				'error'  => (string) $error,
			)
		);
	}

	/**
	 * Sample context for the email preview (the preview order is not real).
	 *
	 * @param WC_Email $email Email being previewed.
	 * @return WC_Email
	 */
	public function preview( $email ) {
		if ( ! $email instanceof WPDEVART_CEO_Email ) {
			return $email;
		}

		$summary = array(
			__( 'T-shirt: size M → L', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			__( 'Mug: 2 → 1', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
		$address = '1 Example Street, Example City, 10001';
		$samples = array(
			'wpdevart_ceo_order_changed'       => array(
				'summary'    => $summary,
				'refund'     => 10,
				'pay_url'    => home_url( '/' ),
				'pay_amount' => 5,
			),
			'wpdevart_ceo_order_cancelled'     => array(
				'refund' => 30,
				'reason' => __( 'I ordered by mistake', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'wpdevart_ceo_request_received'    => array(
				'type'   => 'cancel',
				'reason' => __( 'I ordered by mistake', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'wpdevart_ceo_request_declined'    => array(
				'type'    => 'cancel',
				'message' => __( 'Your order has already left our warehouse.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'wpdevart_ceo_admin_order_changed' => array(
				'summary'    => $summary,
				'refund'     => 10,
				'pay_amount' => 5,
			),
			'wpdevart_ceo_admin_new_request'   => array(
				'type'    => 'address',
				'address' => $address,
			),
			'wpdevart_ceo_admin_manual_refund' => array(
				'amount' => 10,
				'error'  => __( 'This payment method cannot refund automatically.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
		);

		$email->context = isset( $samples[ $email->id ] ) ? $samples[ $email->id ] : array();

		return $email;
	}

	/**
	 * Let WooCommerce's block email editor handle the plugin's emails, from
	 * WooCommerce 10.8: it reads each email's own block template from then on
	 * (template_block), and the plugin's part of the email reaches block
	 * emails through woocommerce_email_general_block_content (10.5). On older
	 * versions the emails stay classic, with all their content.
	 *
	 * @param mixed $ids Email ids.
	 * @return array
	 */
	public function block_ids( $ids ) {
		$ids = is_array( $ids ) ? $ids : array();

		if ( ! self::block_editor_supported() ) {
			return $ids;
		}

		foreach ( array_keys( self::classes() ) as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Whether this WooCommerce renders the plugin's emails in the block email
	 * editor correctly (10.8 or newer).
	 *
	 * @param string|null $version WooCommerce version (null: the one running).
	 * @return bool
	 */
	public static function block_editor_supported( $version = null ) {
		if ( null === $version ) {
			$version = defined( 'WC_VERSION' ) ? WC_VERSION : '0';
		}

		return version_compare( (string) $version, '10.8.0', '>=' );
	}

	/**
	 * The plugin's part of a block email (##WOO_CONTENT##, before the order
	 * details WooCommerce adds).
	 *
	 * @param bool     $sent_to_admin Whether the email goes to the store.
	 * @param bool     $plain_text    Plain text.
	 * @param WC_Email $email         Email.
	 */
	public function block_content( $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! $email instanceof WPDEVART_CEO_Email || ! $email->object instanceof WC_Order ) {
			return;
		}

		$args = $email->template_args( false );

		wpdevart_ceo_get_template(
			'emails/email-body.php',
			array(
				'body'       => $args['body'],
				'plain_text' => false,
			)
		);
	}
}
