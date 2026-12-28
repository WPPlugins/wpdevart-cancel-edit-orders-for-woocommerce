<?php
/**
 * Cancel/Edit Orders › Requests: every cancellation and change request
 * waiting for the store, with Approve and Decline (with a message to the
 * customer), one by one or in bulk.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Requests screen (admin requests only).
 */
class WPDEVART_CEO_Requests_Screen {

	/**
	 * Page slug.
	 */
	const PAGE = 'wpdevart-ceo-requests';

	/**
	 * admin-post action.
	 */
	const ACTION = 'wpdevart_ceo_requests';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Constructor: hooks only.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 61 );
		add_filter( 'wpdevart_ceo_shell_hooks', array( $this, 'shell_hook' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * The badge and table styles of the order screens.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( $hook ) {
		if ( '' !== $this->hook && $hook === $this->hook ) {
			wp_enqueue_style( 'wpdevart-ceo-admin', WPDEVART_CEO_PLUGIN_URL . 'assets/css/wpdevart-ceo-admin.css', array(), wpdevart_ceo_asset_version( 'assets/css/wpdevart-ceo-admin.css' ) );
		}
	}

	/**
	 * URL of the screen, optionally focused on one order.
	 *
	 * @param WC_Order|null $order Order.
	 * @return string
	 */
	public static function url( $order = null ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );

		return $order instanceof WC_Order ? add_query_arg( 'order', $order->get_id(), $url ) . '#wpdevart-ceo-request-' . $order->get_id() : $url;
	}

	/**
	 * Number of open requests (cached for a minute).
	 *
	 * @return int
	 */
	public static function count() {
		$count = get_transient( 'wpdevart_ceo_request_count' );

		if ( false === $count ) {
			$count = count(
				wc_get_orders(
					array(
						'status' => array( 'wc-' . WPDEVART_CEO_Statuses::CANCEL_REQUEST, 'wc-' . WPDEVART_CEO_Statuses::CHANGE_REQUEST ),
						'limit'  => 100,
						'return' => 'ids',
						'type'   => 'shop_order',
					)
				)
			);
			set_transient( 'wpdevart_ceo_request_count', $count, MINUTE_IN_SECONDS );
		}

		return (int) $count;
	}

	/**
	 * Submenu with a count bubble, right after Settings.
	 */
	public function add_menu() {
		$count = self::count();
		$label = __( 'Requests', 'wpdevart-cancel-edit-orders-for-woocommerce' );

		if ( $count ) {
			$label .= ' <span class="awaiting-mod count-' . absint( $count ) . '"><span class="pending-count">' . absint( $count ) . '</span></span>';
		}

		$this->hook = (string) add_submenu_page(
			WPDEVART_CEO_Settings::PAGE,
			__( 'Requests', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			$label,
			wpdevart_ceo_capability( 'orders' ),
			self::PAGE,
			array( $this, 'render' ),
			1
		);
	}

	/**
	 * The screen uses the plugin's admin look.
	 *
	 * @param string[] $hooks Shell screen hooks.
	 * @return string[]
	 */
	public function shell_hook( $hooks ) {
		$hooks[] = 'cancel-edit-orders_page_' . self::PAGE;

		if ( '' !== $this->hook ) {
			$hooks[] = $this->hook;
		}

		return $hooks;
	}

	/**
	 * Render the screen.
	 */
	public function render() {
		if ( ! wpdevart_ceo_current_user_can( 'orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );
		}

		$orders = wc_get_orders(
			array(
				'status'  => array( 'wc-' . WPDEVART_CEO_Statuses::CANCEL_REQUEST, 'wc-' . WPDEVART_CEO_Statuses::CHANGE_REQUEST ),
				'limit'   => 100,
				'orderby' => 'date',
				'order'   => 'ASC',
				'type'    => 'shop_order',
			)
		);
		$focus  = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only focus.
		?>
		<div class="wrap wpdevart-ceo-a-wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Requests', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h1>
			<?php WPDEVART_CEO_Settings::render_header( __( 'Requests', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ); ?>

			<div class="wpdevart-ceo-a-card wpdevart-ceo-requests">
				<?php
				/**
				 * Print something at the top of the Requests screen (the premium
				 * add-on lists EU withdrawals sent with WooCommerce's form there).
				 *
				 * @since API level 2.
				 *
				 * @param WC_Order[] $orders The open requests shown below.
				 */
				do_action( 'wpdevart_ceo_requests_screen_before', $orders );
				?>
				<?php if ( ! $orders ) : ?>
					<div class="wpdevart-ceo-requests__empty">
						<span class="wpdevart-ceo-requests__empty-icon" aria-hidden="true"><?php echo wp_kses( wpdevart_ceo_icon( 'check' ), wpdevart_ceo_kses_icon() ); ?></span>
						<h2 class="wpdevart-ceo-requests__empty-title"><?php esc_html_e( 'No requests waiting', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></h2>
						<p class="wpdevart-ceo-requests__empty-text"><?php esc_html_e( 'When a customer asks to cancel a paid order, or to move it to an address with a different shipping cost or tax, the request appears here for you to approve or decline.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></p>
					</div>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wpdevart-ceo-bulk">
						<?php wp_nonce_field( self::ACTION ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
						<p class="wpdevart-ceo-requests__bulk">
							<label class="screen-reader-text" for="wpdevart-ceo-bulk-action"><?php esc_html_e( 'Bulk action', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></label>
							<select id="wpdevart-ceo-bulk-action" name="bulk">
								<option value=""><?php esc_html_e( 'Bulk actions', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></option>
								<option value="approve"><?php esc_html_e( 'Approve', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></option>
								<option value="decline"><?php esc_html_e( 'Decline', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></option>
							</select>
							<button type="submit" class="button"><?php esc_html_e( 'Apply', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
						</p>
					</form>
					<table class="widefat striped wpdevart-ceo-requests__table">
						<thead>
							<tr>
								<td class="check-column" data-title="<?php esc_attr_e( 'Select all', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>"><input type="checkbox" id="wpdevart-ceo-check-all" form="wpdevart-ceo-bulk" aria-label="<?php esc_attr_e( 'Select all', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>" /></td>
								<th scope="col"><?php esc_html_e( 'Order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Request', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Details', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Asked', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Decision', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $orders as $order ) : ?>
								<?php
								if ( ! $order instanceof WC_Order ) {
									continue;
								}

								$request = WPDEVART_CEO_Order::get_request( $order );
								$data    = $request && isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();
								$cancel  = ! $request || 'cancel' === $request['type'];
								$by_hand = $request && ! empty( $data['manual'] );
								?>
								<tr id="wpdevart-ceo-request-<?php echo esc_attr( (string) $order->get_id() ); ?>" class="<?php echo $focus === $order->get_id() ? 'is-focus' : ''; ?>">
									<th scope="row" class="check-column"><input type="checkbox" name="orders[]" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" form="wpdevart-ceo-bulk" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: order number. */ __( 'Select order %s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number() ) ); ?>" /></th>
									<td data-title="<?php esc_attr_e( 'Order', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
										<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><strong>#<?php echo esc_html( $order->get_order_number() ); ?></strong></a><br />
										<?php echo esc_html( $order->get_formatted_billing_full_name() ); ?><br />
										<?php echo wp_kses_post( $order->get_formatted_order_total() ); ?>
									</td>
									<td data-title="<?php esc_attr_e( 'Request', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>"><span class="wpdevart-ceo-badge wpdevart-ceo-badge--warn"><?php echo esc_html( $cancel ? __( 'Cancel the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : ( $by_hand ? __( 'Change the order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) : __( 'Change the address', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ) ); ?></span></td>
									<td data-title="<?php esc_attr_e( 'Details', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
										<?php if ( $by_hand ) : ?>
											<span class="description"><?php echo esc_html( WPDEVART_CEO_Admin_Orders::manual_request_text( $request ) ); ?></span><br />
										<?php endif; ?>
										<?php if ( $cancel ) : ?>
											<?php if ( ! empty( $data['reason'] ) ) : ?>
												<?php echo esc_html( $data['reason'] ); ?><br />
											<?php endif; ?>
											<?php if ( ! empty( $data['comment'] ) ) : ?>
												<em><?php echo esc_html( $data['comment'] ); ?></em><br />
											<?php endif; ?>
											<?php
											$plan = WPDEVART_CEO_Changes::plan_cancel( $order, WPDEVART_CEO_Admin_Orders::approval_args( $request ) );

											if ( $plan['refund'] > 0 ) {
												echo '<span class="description">' . wp_kses_post( WPDEVART_CEO_Admin_Orders::approve_refund_text( $order, $plan, true ) ) . '</span>';
											}
											?>
										<?php elseif ( ! $by_hand && ! empty( $data['erased'] ) ) : ?>
											<?php esc_html_e( 'The customer\'s personal data was erased, so this address change can only be declined.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>
										<?php elseif ( ! $by_hand ) : ?>
											<?php echo wp_kses_post( WC()->countries->get_formatted_address( isset( $data['fields'] ) ? (array) $data['fields'] : array() ) ); ?>
											<br /><span class="description"><?php esc_html_e( 'Shipping and tax are not recalculated.', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></span>
										<?php endif; ?>
									</td>
									<td data-title="<?php esc_attr_e( 'Asked', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>"><?php echo esc_html( $request && ! empty( $request['created'] ) ? sprintf( /* translators: %s: time span, such as "5 mins". */ __( '%s ago', 'wpdevart-cancel-edit-orders-for-woocommerce' ), human_time_diff( (int) $request['created'] ) ) : '—' ); ?></td>
									<td data-title="<?php esc_attr_e( 'Decision', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?>">
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpdevart-ceo-requests__decide">
											<?php wp_nonce_field( self::ACTION ); ?>
											<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
											<input type="hidden" name="orders[]" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
											<button type="submit" name="bulk" value="approve" class="button button-primary"><?php esc_html_e( 'Approve', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
											<details<?php echo $focus === $order->get_id() ? ' open' : ''; ?>>
												<summary><?php esc_html_e( 'Decline…', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></summary>
												<label for="wpdevart-ceo-msg-<?php echo esc_attr( (string) $order->get_id() ); ?>"><?php esc_html_e( 'Message to the customer (optional)', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></label>
												<textarea id="wpdevart-ceo-msg-<?php echo esc_attr( (string) $order->get_id() ); ?>" name="message" rows="2"></textarea>
												<button type="submit" name="bulk" value="decline" class="button"><?php esc_html_e( 'Decline', 'wpdevart-cancel-edit-orders-for-woocommerce' ); ?></button>
											</details>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
		wp_print_inline_script_tag( '(function(){var a=document.getElementById("wpdevart-ceo-check-all");if(!a){return;}a.addEventListener("change",function(){document.querySelectorAll("input[name=\'orders[]\'][form=\'wpdevart-ceo-bulk\']").forEach(function(c){c.checked=a.checked;});});})();' );
	}

	/**
	 * Approve or decline one or more requests.
	 */
	public function handle() {
		check_admin_referer( self::ACTION );

		if ( ! wpdevart_ceo_current_user_can( 'orders' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpdevart-cancel-edit-orders-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$do      = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$ids     = isset( $_POST['orders'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['orders'] ) ) ) : array();
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$done    = 0;

		if ( in_array( $do, array( 'approve', 'decline' ), true ) ) {
			foreach ( $ids as $id ) {
				$order = WPDEVART_CEO_Order::get( $id );

				if ( ! $order ) {
					continue;
				}

				$result = WPDEVART_CEO_Admin_Orders::run( $order, $do, $message );

				if ( is_wp_error( $result ) ) {
					/* translators: 1: order number, 2: error message. */
					wpdevart_ceo_add_notice( sprintf( __( 'Order #%1$s: %2$s', 'wpdevart-cancel-edit-orders-for-woocommerce' ), $order->get_order_number(), wp_strip_all_tags( $result->get_error_message() ) ), 'error' );
				} else {
					++$done;
				}
			}
		}

		delete_transient( 'wpdevart_ceo_request_count' );

		if ( $done ) {
			wpdevart_ceo_add_notice(
				'approve' === $do
					/* translators: %s: number of requests. */
					? sprintf( _n( '%s request approved.', '%s requests approved.', $done, 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $done ) )
					/* translators: %s: number of requests. */
					: sprintf( _n( '%s request declined.', '%s requests declined.', $done, 'wpdevart-cancel-edit-orders-for-woocommerce' ), number_format_i18n( $done ) ),
				'success'
			);
		}

		wp_safe_redirect( self::url() );
		exit;
	}
}
