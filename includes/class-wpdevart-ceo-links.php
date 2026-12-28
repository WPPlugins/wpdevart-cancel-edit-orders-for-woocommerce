<?php
/**
 * Links to the "Change my order" page.
 *
 * Customers with an account use the My Account endpoint (they log in, as for
 * WooCommerce's own order pages). Guest orders use a signed link:
 * ?wpdevart-ceo={order_id}.{expires}.{sig} on the My Account page. The
 * signature is an HMAC keyed by the order key, wp_salt( 'auth' ) and a
 * rotatable secret, over the order id, the expiry and the billing email, so
 * a new order key, salt or secret, or a changed billing email kills older
 * links. A link expires with the time to change. Opening a link never changes
 * anything: every change is a POST with a nonce.
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Change-page links (static helpers).
 */
class WPDEVART_CEO_Links {

	/**
	 * My Account endpoint of the change page.
	 */
	const ENDPOINT = 'change-order';

	/**
	 * Query argument carrying a guest token.
	 */
	const QUERY = 'wpdevart-ceo';

	/**
	 * Option holding the signing secret (autoload no).
	 */
	const SECRET_OPTION = 'wpdevart_ceo_link_secret';

	/**
	 * Token format: order id, expiry, 32 hex signature characters.
	 */
	const TOKEN_PATTERN = '/^(\d{1,20})\.(\d{1,12})\.([a-f0-9]{32})$/';

	/**
	 * The signing secret, created on first use (the first stored value wins).
	 *
	 * @return string
	 */
	private static function secret() {
		$secret = get_option( self::SECRET_OPTION );

		if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
			return $secret;
		}

		$new = wp_generate_password( 64, true, true );

		if ( add_option( self::SECRET_OPTION, $new, '', false ) ) {
			return $new;
		}

		wp_cache_delete( self::SECRET_OPTION, 'options' );
		$secret = get_option( self::SECRET_OPTION );

		if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
			return $secret;
		}

		update_option( self::SECRET_OPTION, $new, false );

		return $new;
	}

	/**
	 * Signature of a token.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $expires Expiry timestamp.
	 * @return string 32 hex characters.
	 */
	private static function signature( WC_Order $order, $expires ) {
		$key  = hash_hmac( 'sha256', (string) $order->get_order_key(), wp_salt( 'auth' ) . self::secret() );
		$data = 'ceo|v1|' . $order->get_id() . '|' . (int) $expires . '|' . strtolower( (string) $order->get_billing_email() );

		return substr( hash_hmac( 'sha256', $data, $key ), 0, 32 );
	}

	/**
	 * When a guest link expires: with the time to change, 30 days from now
	 * for orders that can be cancelled while unpaid, or with the release of a
	 * pre-order that can be cancelled until then. An hour of grace lets a
	 * customer who opens the link at the last minute still see the result.
	 *
	 * @param WC_Order $order Order.
	 * @return int Timestamp.
	 */
	private static function expiry( WC_Order $order ) {
		$state   = WPDEVART_CEO_Window::state( $order );
		$expires = max( (int) $state['deadline'], (int) $state['cancel_deadline'], time() ) + HOUR_IN_SECONDS;

		if ( $state['unpaid'] && ! WPDEVART_CEO_Order::is_cod( $order ) ) {
			$expires = max( $expires, time() + 30 * DAY_IN_SECONDS );
		}

		// WpDevArt Pre-Orders: the link from the thank-you page or the
		// confirmation email is the guest's only one, and cancelling stays open
		// until the release (a year for a pre-order without a date).
		$release = WPDEVART_CEO_Own_Plugins::cancel_until( $order );

		if ( $release ) {
			$expires = max( $expires, $release + HOUR_IN_SECONDS );
		}

		return $expires;
	}

	/**
	 * Whether the order belongs to a customer account (opened through My
	 * Account) rather than a guest (signed link).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_account_order( WC_Order $order ) {
		return $order->get_customer_id() > 0;
	}

	/**
	 * Link to the change page of an order, for its customer.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function url( WC_Order $order ) {
		if ( self::is_account_order( $order ) ) {
			return wc_get_endpoint_url( self::ENDPOINT, (string) $order->get_id(), wc_get_page_permalink( 'myaccount' ) );
		}

		return self::guest_url( $order );
	}

	/**
	 * Signed guest link.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function guest_url( WC_Order $order ) {
		$expires = self::expiry( $order );
		$token   = $order->get_id() . '.' . $expires . '.' . self::signature( $order, $expires );

		return add_query_arg( self::QUERY, $token, wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * Verify a guest token.
	 *
	 * The signature is checked before the expiry, so a forged token learns
	 * nothing about the order.
	 *
	 * @param string $token Token.
	 * @return WC_Order|WP_Error
	 */
	public static function verify( $token ) {
		$invalid = new WP_Error( 'wpdevart_ceo_link_invalid', __( 'This link is not valid. Please copy the whole link from your order email.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) );

		if ( ! is_string( $token ) || ! preg_match( self::TOKEN_PATTERN, $token, $parts ) ) {
			return $invalid;
		}

		$order = WPDEVART_CEO_Order::get( absint( $parts[1] ) );

		if ( ! $order || 'shop_order' !== $order->get_type() || WPDEVART_CEO_Order::is_difference_order( $order ) ) {
			return $invalid;
		}

		if ( ! hash_equals( self::signature( $order, (int) $parts[2] ), $parts[3] ) ) {
			return $invalid;
		}

		if ( (int) $parts[2] < time() ) {
			return new WP_Error( 'wpdevart_ceo_link_expired', WPDEVART_CEO_Frontend::message( 'msg_closed', $order ) );
		}

		return $order;
	}

	/**
	 * Whether this browser confirmed it may change a guest order: it placed
	 * the order (the thank-you page marked it), or the visitor typed the
	 * order's email address. Kept in the WooCommerce session.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function guest_verified( WC_Order $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}

		$ids = WC()->session->get( 'wpdevart_ceo_verified', array() );

		return is_array( $ids ) && in_array( (int) $order->get_id(), array_map( 'intval', $ids ), true );
	}

	/**
	 * Remember in the session that this browser may change a guest order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function mark_verified( WC_Order $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		if ( ! WC()->session->has_session() ) {
			// A classic theme's thank-you page is already being sent: the
			// session cookie could not reach the browser, and a mark kept for it
			// would belong to no one. The email check stays open to the guest.
			if ( headers_sent() ) {
				return;
			}

			WC()->session->set_customer_session_cookie( true );
		}

		$ids   = WC()->session->get( 'wpdevart_ceo_verified', array() );
		$ids   = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		$ids[] = (int) $order->get_id();

		WC()->session->set( 'wpdevart_ceo_verified', array_slice( array_values( array_unique( $ids ) ), -20 ) );
	}
}
