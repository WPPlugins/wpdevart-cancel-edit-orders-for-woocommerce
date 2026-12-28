<?php
/**
 * The "Change my order" page: items, addresses, note, "All good" and
 * cancellation, each confirmed before anything changes.
 *
 * Override by copying to yourtheme/wpdevart-cancel-edit-orders-for-woocommerce/change-order.php.
 * Keep the form field names: the plugin reads them.
 *
 * @package WPDEVART_CEO
 *
 * @var array $args order, state, access, page_url, preview, reasons, items, pay_links, test_mode, time_left, nonce_name, nonce, posted (what the customer typed in a form whose change failed: type, values; or null).
 */

defined( 'ABSPATH' ) || exit;

$wpdevart_ceo_order   = $args['order'];
$wpdevart_ceo_state   = $args['state'];
$wpdevart_ceo_access  = $args['access'];
$wpdevart_ceo_preview = $args['preview'];
$wpdevart_ceo_posted  = isset( $args['posted'] ) && is_array( $args['posted'] ) && isset( $args['posted']['type'], $args['posted']['values'] ) ? $args['posted'] : array(
	'type'   => '',
	'values' => array(),
);
$wpdevart_ceo_button  = 'button' . WPDEVART_CEO_Frontend::button_class(); // The theme's button style on block themes.

/**
 * Hidden fields every form of the page carries.
 */
$wpdevart_ceo_hidden = function ( $action ) use ( $args, $wpdevart_ceo_order, $wpdevart_ceo_access ) {
	echo '<input type="hidden" name="wpdevart_ceo_action" value="' . esc_attr( $action ) . '" />';
	echo '<input type="hidden" name="wpdevart_ceo_order" value="' . esc_attr( (string) $wpdevart_ceo_order->get_id() ) . '" />';
	echo '<input type="hidden" name="wpdevart_ceo_token" value="' . esc_attr( $wpdevart_ceo_access['token'] ) . '" />';
	echo '<input type="hidden" name="' . esc_attr( $args['nonce_name'] ) . '" value="' . esc_attr( $args['nonce'] ) . '" />';
};

$wpdevart_ceo_money = function ( $amount ) use ( $wpdevart_ceo_order ) {
	return wc_price( (float) $amount, array( 'currency' => $wpdevart_ceo_order->get_currency() ) );
};
?>
<div class="wpdevart-ceo-page">
	<?php if ( $args['test_mode'] ) : ?>
		<p class="wpdevart-ceo-page__test"><?php esc_html_e( 'Test mode: only shop managers see this page. Customers will see it once you go live.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
	<?php endif; ?>

	<?php if ( ! $wpdevart_ceo_access['verified'] ) : ?>
		<form method="post" class="wpdevart-ceo-section wpdevart-ceo-verify" action="<?php echo esc_url( $args['page_url'] ); ?>">
			<h2><?php esc_html_e( 'Confirm it is your order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'For your security, please enter the email address you used for this order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<p class="form-row">
				<label for="wpdevart-ceo-email"><?php esc_html_e( 'Email address', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></label>
				<input type="email" class="input-text" id="wpdevart-ceo-email" name="wpdevart_ceo_email" autocomplete="email" required />
			</p>
			<?php $wpdevart_ceo_hidden( 'verify_email' ); ?>
			<p><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?>"><?php esc_html_e( 'Continue', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button></p>
		</form>
		<?php return; ?>
	<?php endif; ?>

	<header class="wpdevart-ceo-page__head">
		<h2 class="wpdevart-ceo-page__title">
			<?php
			/* translators: %s: order number. */
			echo esc_html( sprintf( __( 'Order #%s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_order->get_order_number() ) );
			?>
		</h2>
		<p class="wpdevart-ceo-page__meta">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: order date, 2: order status, 3: order total after refunds. */
					__( 'Placed on %1$s · %2$s · %3$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					wc_format_datetime( $wpdevart_ceo_order->get_date_created() ),
					wc_get_order_status_name( $wpdevart_ceo_order->get_status() ),
					WPDEVART_CEO_Changes::money( $wpdevart_ceo_order, (float) $wpdevart_ceo_order->get_total() - (float) $wpdevart_ceo_order->get_total_refunded() )
				)
			);
			?>
		</p>
		<?php if ( 'open' === $wpdevart_ceo_state['state'] && ! empty( $wpdevart_ceo_state['cancel_until_release'] ) ) : ?>
			<p class="wpdevart-ceo-box__time">
				<span class="wpdevart-ceo-box__icon" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'clock' ), wpdevart_ceo_kses_icon() ); ?></span>
				<span class="wpdevart-ceo-box__message"><?php echo esc_html( WPDEVART_CEO_Own_Plugins::release_message( $wpdevart_ceo_state ) ); ?></span>
			</p>
		<?php elseif ( 'open' === $wpdevart_ceo_state['state'] && wpdevart_ceo_is_enabled( 'show_countdown' ) && $args['time_left'] > 0 ) : ?>
			<p class="wpdevart-ceo-box__time" data-wpdevart-ceo-left="<?php echo esc_attr( (string) $args['time_left'] ); ?>" data-wpdevart-ceo-end="<?php echo esc_attr( WPDEVART_CEO_Frontend::countdown_end( $wpdevart_ceo_state ) ); ?>" data-wpdevart-ceo-closed="<?php echo esc_attr( wp_strip_all_tags( WPDEVART_CEO_Frontend::message( 'msg_closed', $wpdevart_ceo_order ) ) ); ?>">
				<span class="wpdevart-ceo-box__icon" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'clock' ), wpdevart_ceo_kses_icon() ); ?></span>
				<span class="wpdevart-ceo-box__message"><?php echo WPDEVART_CEO_Frontend::message( 'msg_window', $wpdevart_ceo_order, array(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and wp_kses(). ?></span>
			</p>
		<?php endif; ?>
	</header>

	<?php foreach ( $args['pay_links'] as $wpdevart_ceo_link ) : ?>
		<div class="wpdevart-ceo-section wpdevart-ceo-section--pay">
			<p>
				<?php echo WPDEVART_CEO_Frontend::message( 'msg_pay', $wpdevart_ceo_order, array( '{amount}' => $wpdevart_ceo_link['amount'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and wp_kses(). ?>
			</p>
			<p>
				<a class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-pay" href="<?php echo esc_url( $wpdevart_ceo_link['url'] ); ?>">
					<?php
					/* translators: %s: amount. */
					echo esc_html( sprintf( __( 'Pay %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_link['amount'] ) );
					?>
				</a>
			</p>
			<?php
			/**
			 * Fires in a pay box of the change page, after its pay button (the
			 * premium add-on offers the customer's saved card here).
			 *
			 * @since API level 2.
			 *
			 * @param array    $link   id, order_number, amount, url.
			 * @param array    $args   Template arguments.
			 * @param callable $hidden Prints the hidden fields of a form for an action.
			 * @param string   $button Button classes.
			 */
			do_action( 'wpdevart_ceo_pay_box', $wpdevart_ceo_link, $args, $wpdevart_ceo_hidden, $wpdevart_ceo_button );
			?>
		</div>
	<?php endforeach; ?>

	<?php if ( 'request' === $wpdevart_ceo_state['state'] ) : ?>
		<form method="post" class="wpdevart-ceo-section wpdevart-ceo-section--request" action="<?php echo esc_url( $args['page_url'] ); ?>">
			<h3>
				<?php
				echo esc_html(
					isset( $wpdevart_ceo_state['request']['type'] ) && 'cancel' === $wpdevart_ceo_state['request']['type']
						? __( 'Your cancellation request is waiting for the store', 'wpdevart-cancel-edit-orders-for-woocommerce' )
						: __( 'Your change request is waiting for the store', 'wpdevart-cancel-edit-orders-for-woocommerce' )
				);
				?>
			</h3>
			<p><?php esc_html_e( 'We will email you as soon as it is decided. Changed your mind? Withdraw the request and your order stays as it was.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<?php $wpdevart_ceo_hidden( 'withdraw' ); ?>
			<p><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?>"><?php esc_html_e( 'Withdraw my request', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button></p>
		</form>
		<?php return; ?>
	<?php endif; ?>

	<?php if ( 'open' !== $wpdevart_ceo_state['state'] ) : ?>
		<div class="wpdevart-ceo-section wpdevart-ceo-section--closed">
			<p><?php echo WPDEVART_CEO_Frontend::message( 'msg_closed', $wpdevart_ceo_order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and wp_kses(). ?></p>
		</div>
		<?php return; ?>
	<?php endif; ?>

	<?php if ( $wpdevart_ceo_preview && 'items' === $wpdevart_ceo_preview['type'] ) : ?>
		<?php $wpdevart_ceo_plan = $wpdevart_ceo_preview['plan']; ?>
		<form method="post" class="wpdevart-ceo-section wpdevart-ceo-preview" action="<?php echo esc_url( $args['page_url'] ); ?>">
			<h3><?php esc_html_e( 'Please check your changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h3>
			<ul class="wpdevart-ceo-preview__list">
				<?php foreach ( $wpdevart_ceo_plan['summary'] as $wpdevart_ceo_line ) : ?>
					<li><?php echo esc_html( $wpdevart_ceo_line ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $wpdevart_ceo_plan['refund'] > 0 ) : ?>
				<p class="wpdevart-ceo-preview__money">
					<?php
					echo wp_kses_post(
						WPDEVART_CEO_Money::gateway_can_refund( $wpdevart_ceo_order )
							/* translators: %s: amount. */
							? sprintf( __( 'You get back %s to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_money( $wpdevart_ceo_plan['refund'] ) )
							/* translators: %s: amount. */
							: sprintf( __( 'You get back %s: the store refunds it to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_money( $wpdevart_ceo_plan['refund'] ) )
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( $wpdevart_ceo_plan['charge'] > 0 ) : ?>
				<p class="wpdevart-ceo-preview__money">
					<?php
					// Fewer units and cheaper options change at once; only the part
					// that costs more waits for the payment.
					echo wp_kses_post(
						sprintf(
							! empty( $wpdevart_ceo_plan['refund_lines'] ) || ! empty( $wpdevart_ceo_plan['immediate_swaps'] )
								/* translators: %s: amount. */
								? __( 'You pay %s more. After you confirm, we show you a payment link. The changes that cost more are made once you pay; the others are made at once.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
								/* translators: %s: amount. */
								: __( 'You pay %s more. After you confirm, we show you a payment link; your order stays as it was until you pay.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
							$wpdevart_ceo_money( $wpdevart_ceo_plan['charge'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( $wpdevart_ceo_plan['unpaid'] ) : ?>
				<p class="wpdevart-ceo-preview__money"><?php esc_html_e( 'Your order total is worked out again; nothing is charged or refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $wpdevart_ceo_preview['input'] as $wpdevart_ceo_item_id => $wpdevart_ceo_change ) : ?>
				<?php if ( isset( $wpdevart_ceo_change['qty'] ) ) : ?>
					<input type="hidden" name="wpdevart_ceo_items[<?php echo esc_attr( (string) $wpdevart_ceo_item_id ); ?>][qty]" value="<?php echo esc_attr( (string) $wpdevart_ceo_change['qty'] ); ?>" />
				<?php endif; ?>
				<input type="hidden" name="wpdevart_ceo_items[<?php echo esc_attr( (string) $wpdevart_ceo_item_id ); ?>][variation_id]" value="<?php echo esc_attr( (string) ( isset( $wpdevart_ceo_change['variation_id'] ) ? $wpdevart_ceo_change['variation_id'] : 0 ) ); ?>" />
			<?php endforeach; ?>
			<input type="hidden" name="wpdevart_ceo_expect_refund" value="<?php echo esc_attr( wc_format_decimal( $wpdevart_ceo_plan['refund'] ) ); ?>" />
			<input type="hidden" name="wpdevart_ceo_expect_charge" value="<?php echo esc_attr( wc_format_decimal( $wpdevart_ceo_plan['charge'] ) ); ?>" />
			<?php $wpdevart_ceo_hidden( 'items_confirm' ); ?>
			<p class="wpdevart-ceo-actions">
				<button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> alt wpdevart-ceo-confirm"><?php esc_html_e( 'Confirm changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
				<a class="wpdevart-ceo-back" href="<?php echo esc_url( $args['page_url'] ); ?>"><?php esc_html_e( 'Back', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></a>
			</p>
		</form>
		<?php return; ?>
	<?php endif; ?>

	<?php if ( $wpdevart_ceo_preview && 'cancel' === $wpdevart_ceo_preview['type'] ) : ?>
		<?php
		$wpdevart_ceo_plan = $wpdevart_ceo_preview['plan'];

		/**
		 * Print something before the cancel confirmation, in its own form (the
		 * premium add-on's offer to keep the order). The confirmation follows
		 * unchanged: an offer never blocks the cancel.
		 *
		 * @since API level 2.
		 *
		 * @param WC_Order $order  Order.
		 * @param array    $plan   WPDEVART_CEO_Changes::plan_cancel().
		 * @param array    $input  The customer's reason and comment.
		 * @param array    $args   Template arguments (page_url...).
		 * @param callable $hidden Prints the hidden fields of a form for an action.
		 * @param string   $button Button classes.
		 */
		do_action( 'wpdevart_ceo_cancel_preview_before', $wpdevart_ceo_order, $wpdevart_ceo_plan, $wpdevart_ceo_preview['input'], $args, $wpdevart_ceo_hidden, $wpdevart_ceo_button );
		?>
		<form method="post" class="wpdevart-ceo-section wpdevart-ceo-preview wpdevart-ceo-preview--cancel" action="<?php echo esc_url( $args['page_url'] ); ?>">
			<h3><?php esc_html_e( 'Cancel this order?', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h3>
			<p>
				<?php
				if ( 'request' === $wpdevart_ceo_plan['mode'] ) {
					$wpdevart_ceo_headline = esc_html__( 'We will send your cancellation request to the store. Your order is not packed while the store decides, and you get an email with the answer.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				} elseif ( 'unpaid' === $wpdevart_ceo_plan['mode'] || $wpdevart_ceo_plan['refund'] <= 0 ) {
					$wpdevart_ceo_headline = esc_html__( 'Your order will be cancelled at once.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
				} elseif ( $wpdevart_ceo_plan['manual'] ) {
					/* translators: %s: amount. */
					$wpdevart_ceo_headline = sprintf( __( 'Your order will be cancelled at once, and the store will refund %s to you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_money( $wpdevart_ceo_plan['refund'] ) );
				} else {
					/* translators: %s: amount. */
					$wpdevart_ceo_headline = sprintf( __( 'Your order will be cancelled at once, and %s refunded to your payment method.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_money( $wpdevart_ceo_plan['refund'] ) );
				}

				/**
				 * Filter the first sentence of the cancel confirmation (HTML;
				 * escape what you add), such as a refund given as store credit.
				 *
				 * @since API level 2.
				 *
				 * @param string   $headline Sentence (HTML).
				 * @param WC_Order $order    Order.
				 * @param array    $plan     WPDEVART_CEO_Changes::plan_cancel().
				 * @param array    $input    The customer's reason and comment.
				 */
				echo wp_kses_post( (string) apply_filters( 'wpdevart_ceo_cancel_headline', $wpdevart_ceo_headline, $wpdevart_ceo_order, $wpdevart_ceo_plan, $wpdevart_ceo_preview['input'] ) );
				?>
			</p>
			<?php if ( ! empty( $wpdevart_ceo_plan['notes'] ) ) : ?>
				<ul class="wpdevart-ceo-preview__list">
					<?php foreach ( (array) $wpdevart_ceo_plan['notes'] as $wpdevart_ceo_note ) : ?>
						<li><?php echo esc_html( (string) $wpdevart_ceo_note ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php
			/**
			 * Print extra fields of the cancel confirmation (inside its form).
			 *
			 * @since API level 2.
			 *
			 * @param WC_Order $order Order.
			 * @param array    $plan  WPDEVART_CEO_Changes::plan_cancel().
			 * @param array    $input The customer's reason and comment.
			 */
			do_action( 'wpdevart_ceo_cancel_confirm_fields', $wpdevart_ceo_order, $wpdevart_ceo_plan, $wpdevart_ceo_preview['input'] );
			?>
			<input type="hidden" name="wpdevart_ceo_reason" value="<?php echo esc_attr( $wpdevart_ceo_preview['input']['reason'] ); ?>" />
			<input type="hidden" name="wpdevart_ceo_comment" value="<?php echo esc_attr( $wpdevart_ceo_preview['input']['comment'] ); ?>" />
			<input type="hidden" name="wpdevart_ceo_expect_refund" value="<?php echo esc_attr( wc_format_decimal( $wpdevart_ceo_plan['refund'] ) ); ?>" />
			<?php $wpdevart_ceo_hidden( 'cancel_confirm' ); ?>
			<p class="wpdevart-ceo-actions">
				<button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> alt wpdevart-ceo-confirm wpdevart-ceo-confirm--cancel"><?php echo esc_html( 'request' === $wpdevart_ceo_plan['mode'] ? __( 'Send cancellation request', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Yes, cancel my order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ); ?></button>
				<a class="wpdevart-ceo-back" href="<?php echo esc_url( $args['page_url'] ); ?>"><?php esc_html_e( 'Keep my order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></a>
			</p>
		</form>
		<?php return; ?>
	<?php endif; ?>

	<?php if ( $wpdevart_ceo_preview && ! in_array( $wpdevart_ceo_preview['type'], array( 'items', 'cancel' ), true ) ) : ?>
		<?php
		/**
		 * Print an add-on's own preview (set with
		 * WPDEVART_CEO_Frontend::set_preview()). The page shows only the
		 * preview, like the free plugin's own confirmation steps.
		 *
		 * @since API level 2.
		 *
		 * @param array    $preview The preview.
		 * @param array    $args    Template arguments (order, state, page_url...).
		 * @param callable $hidden  Prints the hidden fields of a form for an action: $hidden( 'my_action' ).
		 * @param string   $button  CSS classes of the theme's buttons.
		 */
		do_action( 'wpdevart_ceo_render_preview', $wpdevart_ceo_preview, $args, $wpdevart_ceo_hidden, $wpdevart_ceo_button );
		?>
		<?php return; ?>
	<?php endif; ?>

	<?php
	$wpdevart_ceo_editable = array_filter(
		$args['items'],
		function ( $row ) {
			return $row['editable'];
		}
	);
	?>

	<?php if ( ( $wpdevart_ceo_state['can_edit_items'] || $wpdevart_ceo_state['can_cancel_items'] ) && $wpdevart_ceo_editable ) : ?>
		<details class="wpdevart-ceo-section" open>
			<summary><h3><?php esc_html_e( 'Items', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h3></summary>
			<form method="post" action="<?php echo esc_url( $args['page_url'] ); ?>">
				<table class="shop_table wpdevart-ceo-items">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Product', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Option', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Quantity', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $args['items'] as $wpdevart_ceo_row ) : ?>
							<?php $wpdevart_ceo_field = 'wpdevart-ceo-item-' . $wpdevart_ceo_row['id']; ?>
							<tr>
								<th scope="row" class="wpdevart-ceo-items__name">
									<?php echo esc_html( $wpdevart_ceo_row['product'] instanceof WC_Product_Variation ? $wpdevart_ceo_row['product']->get_title() : $wpdevart_ceo_row['name'] ); ?>
									<?php if ( ! $wpdevart_ceo_row['editable'] ) : ?>
										<span class="wpdevart-ceo-items__note"><?php esc_html_e( 'This item can\'t be changed online.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span>
									<?php endif; ?>
								</th>
								<td data-title="<?php esc_attr_e( 'Option', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
									<?php if ( $wpdevart_ceo_row['options'] ) : ?>
										<label class="screen-reader-text" for="<?php echo esc_attr( $wpdevart_ceo_field . '-option' ); ?>">
											<?php
											/* translators: %s: product name. */
											echo esc_html( sprintf( __( 'Option for %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_row['name'] ) );
											?>
										</label>
										<select id="<?php echo esc_attr( $wpdevart_ceo_field . '-option' ); ?>" name="wpdevart_ceo_items[<?php echo esc_attr( (string) $wpdevart_ceo_row['id'] ); ?>][variation_id]">
											<option value="0"><?php echo esc_html( $wpdevart_ceo_row['current'] ); ?></option>
											<?php foreach ( $wpdevart_ceo_row['options'] as $wpdevart_ceo_var_id => $wpdevart_ceo_label ) : ?>
												<option value="<?php echo esc_attr( (string) $wpdevart_ceo_var_id ); ?>"><?php echo esc_html( $wpdevart_ceo_label ); ?></option>
											<?php endforeach; ?>
										</select>
									<?php else : ?>
										<?php echo esc_html( '' !== $wpdevart_ceo_row['current'] ? $wpdevart_ceo_row['current'] : '—' ); ?>
									<?php endif; ?>
								</td>
								<td data-title="<?php esc_attr_e( 'Quantity', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
									<?php if ( $wpdevart_ceo_row['min'] !== $wpdevart_ceo_row['max'] ) : ?>
										<label class="screen-reader-text" for="<?php echo esc_attr( $wpdevart_ceo_field . '-qty' ); ?>">
											<?php
											/* translators: %s: product name. */
											echo esc_html( sprintf( __( 'Quantity of %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $wpdevart_ceo_row['name'] ) );
											?>
										</label>
										<input type="number" class="input-text qty" id="<?php echo esc_attr( $wpdevart_ceo_field . '-qty' ); ?>" name="wpdevart_ceo_items[<?php echo esc_attr( (string) $wpdevart_ceo_row['id'] ); ?>][qty]" value="<?php echo esc_attr( (string) $wpdevart_ceo_row['qty'] ); ?>" min="<?php echo esc_attr( (string) $wpdevart_ceo_row['min'] ); ?>" max="<?php echo esc_attr( (string) $wpdevart_ceo_row['max'] ); ?>" step="1" inputmode="numeric" />
									<?php else : ?>
										<?php echo esc_html( (string) $wpdevart_ceo_row['qty'] ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $wpdevart_ceo_state['can_cancel_items'] ) : ?>
					<p class="wpdevart-ceo-hint"><?php esc_html_e( 'Set a quantity to 0 to cancel that item.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php $wpdevart_ceo_hidden( 'items_preview' ); ?>
				<p class="wpdevart-ceo-actions"><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?>"><?php esc_html_e( 'Review changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button></p>
			</form>
		</details>
	<?php endif; ?>

	<?php
	foreach ( array( 'shipping', 'billing' ) as $wpdevart_ceo_type ) :
		if ( empty( $wpdevart_ceo_state[ 'can_edit_' . $wpdevart_ceo_type ] ) ) {
			continue;
		}

		$wpdevart_ceo_address = (array) $wpdevart_ceo_order->get_address( $wpdevart_ceo_type );
		$wpdevart_ceo_failed  = $wpdevart_ceo_type === $wpdevart_ceo_posted['type'];

		// The change was refused (a postcode typo, a missing field): the form
		// opens again with what the customer typed.
		if ( $wpdevart_ceo_failed ) {
			$wpdevart_ceo_address = array_merge( $wpdevart_ceo_address, array_map( 'strval', (array) $wpdevart_ceo_posted['values'] ) );
		}

		$wpdevart_ceo_country = ! empty( $wpdevart_ceo_address['country'] ) ? $wpdevart_ceo_address['country'] : WC()->countries->get_base_country();
		$wpdevart_ceo_fields  = WC()->countries->get_address_fields( $wpdevart_ceo_country, $wpdevart_ceo_type . '_' );

		unset( $wpdevart_ceo_fields['billing_email'] );

		if ( ! isset( $wpdevart_ceo_fields[ $wpdevart_ceo_type . '_phone' ] ) ) {
			$wpdevart_ceo_fields[ $wpdevart_ceo_type . '_phone' ] = array(
				'label'        => __( 'Phone', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'         => 'tel',
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'tel',
				'priority'     => 100,
			);
		}
		?>
		<details class="wpdevart-ceo-section" data-wpdevart-ceo-change<?php echo $wpdevart_ceo_failed ? ' open' : ''; ?>>
			<summary><h3><?php echo esc_html( 'shipping' === $wpdevart_ceo_type ? __( 'Shipping address', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Billing address', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ); ?></h3></summary>
			<form method="post" class="woocommerce-address-fields wpdevart-ceo-address" action="<?php echo esc_url( $args['page_url'] ); ?>">
				<div class="woocommerce-address-fields__field-wrapper">
					<?php
					foreach ( $wpdevart_ceo_fields as $wpdevart_ceo_key => $wpdevart_ceo_field_args ) {
						$wpdevart_ceo_short = substr( $wpdevart_ceo_key, strlen( $wpdevart_ceo_type ) + 1 );

						// The states of this address's country (not the visitor's).
						if ( isset( $wpdevart_ceo_field_args['type'] ) && 'state' === $wpdevart_ceo_field_args['type'] ) {
							$wpdevart_ceo_field_args['country'] = $wpdevart_ceo_country;
						}

						woocommerce_form_field( $wpdevart_ceo_key, $wpdevart_ceo_field_args, isset( $wpdevart_ceo_address[ $wpdevart_ceo_short ] ) ? $wpdevart_ceo_address[ $wpdevart_ceo_short ] : '' );
					}
					?>
				</div>
				<?php if ( 'billing' === $wpdevart_ceo_type ) : ?>
					<p class="wpdevart-ceo-hint"><?php esc_html_e( 'The email address of the order can\'t be changed online.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php $wpdevart_ceo_hidden( $wpdevart_ceo_type ); ?>
				<p class="wpdevart-ceo-actions"><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?>"><?php esc_html_e( 'Save address', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button></p>
			</form>
		</details>
	<?php endforeach; ?>

	<?php if ( $wpdevart_ceo_state['can_edit_note'] ) : ?>
		<?php $wpdevart_ceo_failed = 'note' === $wpdevart_ceo_posted['type']; ?>
		<details class="wpdevart-ceo-section" data-wpdevart-ceo-change<?php echo $wpdevart_ceo_failed ? ' open' : ''; ?>>
			<summary><h3><?php esc_html_e( 'Order note', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h3></summary>
			<form method="post" action="<?php echo esc_url( $args['page_url'] ); ?>">
				<p class="form-row form-row-wide">
					<label for="wpdevart-ceo-note"><?php esc_html_e( 'Notes about your order, for example delivery instructions', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></label>
					<textarea id="wpdevart-ceo-note" class="input-text" name="wpdevart_ceo_note" rows="3" maxlength="1000"><?php echo esc_textarea( $wpdevart_ceo_failed && isset( $wpdevart_ceo_posted['values']['note'] ) ? (string) $wpdevart_ceo_posted['values']['note'] : $wpdevart_ceo_order->get_customer_note() ); ?></textarea>
				</p>
				<?php $wpdevart_ceo_hidden( 'note' ); ?>
				<p class="wpdevart-ceo-actions"><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?>"><?php esc_html_e( 'Save note', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button></p>
			</form>
		</details>
	<?php endif; ?>

	<?php
	/**
	 * Print an add-on's own sections of the change page (before the cancel
	 * section).
	 *
	 * @since API level 2.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $state  Its state.
	 * @param array    $args   Template arguments (page_url, posted...).
	 * @param callable $hidden Prints the hidden fields of a form for an action: $hidden( 'my_action' ).
	 * @param string   $button CSS classes of the theme's buttons.
	 */
	do_action( 'wpdevart_ceo_change_page_sections', $wpdevart_ceo_order, $wpdevart_ceo_state, $args, $wpdevart_ceo_hidden, $wpdevart_ceo_button );
	?>

	<?php if ( $wpdevart_ceo_state['can_cancel'] ) : ?>
		<?php
		$wpdevart_ceo_failed  = 'cancel' === $wpdevart_ceo_posted['type'];
		$wpdevart_ceo_typed   = $wpdevart_ceo_failed ? (array) $wpdevart_ceo_posted['values'] : array();
		$wpdevart_ceo_chosen  = isset( $wpdevart_ceo_typed['reason'] ) ? (string) $wpdevart_ceo_typed['reason'] : '';
		?>
		<details class="wpdevart-ceo-section wpdevart-ceo-section--cancel" id="wpdevart-ceo-cancel"<?php echo $wpdevart_ceo_failed ? ' open' : ''; ?>>
			<summary><h3><?php esc_html_e( 'Cancel the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h3></summary>
			<form method="post" action="<?php echo esc_url( $args['page_url'] ); ?>">
				<?php if ( 'off' !== wpdevart_ceo_get_option( 'reasons_mode' ) && $args['reasons'] ) : ?>
					<p class="form-row form-row-wide">
						<label for="wpdevart-ceo-reason">
							<?php esc_html_e( 'Why do you want to cancel?', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>
							<?php if ( 'required' === wpdevart_ceo_get_option( 'reasons_mode' ) ) : ?>
								<abbr class="required" title="<?php esc_attr_e( 'required', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">*</abbr>
							<?php endif; ?>
						</label>
						<select id="wpdevart-ceo-reason" name="wpdevart_ceo_reason"<?php echo 'required' === wpdevart_ceo_get_option( 'reasons_mode' ) ? ' required' : ''; ?>>
							<option value=""><?php esc_html_e( 'Choose a reason…', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></option>
							<?php foreach ( $args['reasons'] as $wpdevart_ceo_reason ) : ?>
								<option value="<?php echo esc_attr( $wpdevart_ceo_reason ); ?>"<?php selected( $wpdevart_ceo_chosen, $wpdevart_ceo_reason ); ?>><?php echo esc_html( $wpdevart_ceo_reason ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
				<?php endif; ?>
				<?php if ( wpdevart_ceo_is_enabled( 'reason_comment' ) ) : ?>
					<p class="form-row form-row-wide">
						<label for="wpdevart-ceo-comment"><?php esc_html_e( 'Anything you want to tell us (optional)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></label>
						<textarea id="wpdevart-ceo-comment" class="input-text" name="wpdevart_ceo_comment" rows="2" maxlength="1000"><?php echo esc_textarea( isset( $wpdevart_ceo_typed['comment'] ) ? (string) $wpdevart_ceo_typed['comment'] : '' ); ?></textarea>
					</p>
				<?php endif; ?>
				<?php $wpdevart_ceo_hidden( 'cancel_preview' ); ?>
				<p class="wpdevart-ceo-actions"><button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-button--cancel"><?php echo esc_html( wpdevart_ceo_get_option( 'label_cancel' ) ); ?></button></p>
			</form>
		</details>
	<?php endif; ?>

	<?php if ( $wpdevart_ceo_state['can_all_good'] ) : ?>
		<form method="post" class="wpdevart-ceo-allgood" action="<?php echo esc_url( $args['page_url'] ); ?>">
			<?php $wpdevart_ceo_hidden( 'all_good' ); ?>
			<p>
				<button type="submit" class="<?php echo esc_attr( $wpdevart_ceo_button ); ?> wpdevart-ceo-button--allgood"><?php esc_html_e( 'All good, no changes needed', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
				<span class="wpdevart-ceo-hint"><?php esc_html_e( 'We can then prepare your order straight away.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span>
			</p>
		</form>
	<?php endif; ?>
</div>
