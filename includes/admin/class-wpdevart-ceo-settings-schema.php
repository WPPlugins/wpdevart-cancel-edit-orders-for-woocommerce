<?php
/**
 * Settings schema: the tabs, sections and every field of the settings
 * screen. The defaults live in wpdevart_ceo_default_settings(); this class
 * only describes how each key is shown and sanitized.
 *
 * Field keys: id, section, title, type (checkbox, text, textarea, select,
 * multicheck, number, product_cats, message, duration), desc, options,
 * requires (comma-separated: a checkbox id dims the row while it is off;
 * "!id" hides the row while that checkbox is on; an id=value pair hides the
 * row until that value is chosen), allow_empty, min / max (number), wide
 * (the control takes the whole row).
 *
 * @package WPDEVART_CEO
 */

defined( 'ABSPATH' ) || exit;

/**
 * Field definitions of the settings screen (static, no hooks).
 */
class WPDEVART_CEO_Settings_Schema {

	/**
	 * Settings tabs in display order ('premium' stays last).
	 *
	 * @return array Tab labels keyed by tab id.
	 */
	public static function tabs() {
		return array(
			'general'  => __( 'General', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'cancel'   => __( 'Cancellation', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'changes'  => __( 'Changes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'products' => __( 'Products', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'display'  => __( 'Display', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'messages' => __( 'Messages', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'tools'    => __( 'Tools', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'premium'  => __( 'Premium', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);
	}

	/**
	 * Section titles of every tab, in display order.
	 *
	 * @return array Tab id => array( section id => title ).
	 */
	public static function all_sections() {
		$cancel = array(
			'cancel'  => __( 'Cancellation', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			'reasons' => __( 'Reasons', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
		);

		if ( WPDEVART_CEO_Own_Plugins::preorders_active() ) {
			$cancel['preorders'] = __( 'Pre-orders (WpDevArt Pre-Orders)', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		}

		return array(
			'general'  => array(
				'status' => __( 'Status', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'window' => __( 'Time to change or cancel', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'hold'   => __( 'Packing', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'cancel'   => $cancel,
			'changes'  => array(
				'changes' => __( 'What customers can change', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'pay'     => __( 'Paying the difference', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'products' => array(
				'products' => __( 'Products that can\'t be changed or cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'display'  => array(
				'places' => __( 'Where customers find the buttons', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'notes'  => __( 'Order notes', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'messages' => array(
				'buttons'  => __( 'Buttons', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'messages' => __( 'Messages', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'tools'    => array(
				'data' => __( 'Data', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
			),
			'premium'  => array(),
		);
	}

	/**
	 * Section titles of one tab, in display order.
	 *
	 * @param string $tab Tab id.
	 * @return array
	 */
	public static function sections( $tab ) {
		$sections = self::all_sections();

		return isset( $sections[ $tab ] ) ? $sections[ $tab ] : array();
	}

	/**
	 * Order statuses a merchant can open for changes: every registered status
	 * except the final and unpaid ones, the plugin's own, and WpDevArt
	 * Pre-Orders' "Pre-Ordered" (always open: see WPDEVART_CEO_Own_Plugins).
	 *
	 * @return array Status slug (without "wc-") => label.
	 */
	public static function status_options() {
		$options = array();
		$skip    = array( 'pending', 'completed', 'cancelled', 'refunded', 'failed', 'checkout-draft', 'ceo-open', 'ceo-cancel-req', 'ceo-change-req', WPDEVART_CEO_Own_Plugins::PREORDER_STATUS );

		foreach ( function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array() as $key => $label ) {
			$slug = 0 === strpos( $key, 'wc-' ) ? substr( $key, 3 ) : $key;

			if ( ! in_array( $slug, $skip, true ) ) {
				$options[ $slug ] = $label;
			}
		}

		return $options;
	}

	/**
	 * Every field, grouped by tab id.
	 *
	 * @return array Tab id => list of field definitions.
	 */
	public static function fields() {
		$text_hint = __( 'Bold, italics and links are allowed.', 'wpdevart-cancel-edit-orders-for-woocommerce' );
		$fields    = self::base_fields( $text_hint );

		if ( WPDEVART_CEO_Own_Plugins::preorders_active() ) {
			$fields['cancel'][] = array(
				'id'       => 'preorder_cancel',
				'section'  => 'preorders',
				'title'    => __( 'Cancelling a pre-order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'desc'     => __( 'Paid pre-orders wait as "Pre-Ordered" until their release. Customers can change them in the normal time; after it, they can still cancel the whole order until the release date.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'     => 'select',
				'options'  => array(
					'request' => __( 'Until the release, as a request to approve', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'instant' => __( 'Until the release, cancel and refund at once', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'window'  => __( 'Only in the normal time to change', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				),
				'requires' => 'cancel_enabled',
			);
			$fields['cancel'][] = array(
				'id'      => 'preorder_lock_items',
				'section' => 'preorders',
				'title'   => __( 'Lock pre-ordered items', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'desc'    => __( 'Customers cannot change the option or quantity of a pre-ordered item, or cancel it on its own: Pre-Orders manages its stock and release. They can still cancel the whole order.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
				'type'    => 'checkbox',
			);
		}

		return $fields;
	}

	/**
	 * The fields every store has, grouped by tab id.
	 *
	 * @param string $text_hint Help text of the message fields.
	 * @return array
	 */
	private static function base_fields( $text_hint ) {
		return array(
			'general'  => array(
				array(
					'id'      => 'store_mode',
					'section' => 'status',
					'title'   => __( 'Show the Change and Cancel buttons to', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'In test mode only you and other shop managers see the buttons, on your own orders. Place a test order, try a change and a cancellation, then switch to everyone.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'select',
					'options' => array(
						'preview' => __( 'Shop managers only (test mode)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'live'    => __( 'Every customer (live)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					),
				),
				array(
					'id'      => 'window',
					'section' => 'window',
					'title'   => __( 'Time to change an order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Counted from the moment the order is paid (or placed, for orders paid later), as a rolling period in your store time zone: 24 hours always means 24 hours. From 5 minutes to 30 days.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'duration',
				),
				array(
					'id'      => 'cancel_same',
					'section' => 'window',
					'title'   => __( 'Same time for cancellations', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Turn off to give cancellations their own time, for example a shorter one.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'       => 'cancel_window',
					'section'  => 'window',
					'title'    => __( 'Time to cancel an order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'Counted the same way as the time to change.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'duration',
					'requires' => '!cancel_same',
				),
				array(
					'id'      => 'window_statuses',
					'section' => 'window',
					'title'   => __( 'Order statuses customers can change', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Changes stop at once when an order is completed, gets a tracking number, is marked as shipped by WooCommerce, or gets a shipping label, even inside the time above.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'multicheck',
					'options' => self::status_options(),
				),
				array(
					'id'      => 'hold_orders',
					'section' => 'hold',
					'title'   => __( 'Hold paid orders while changes are open', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'New paid orders wait in the status "Open for changes" instead of Processing, so shipping and warehouse tools that pick up Processing orders do not pack them too early. Each order moves to Processing once: when its time to change ends, when the customer confirms nothing needs changing, or when you release it.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
			),
			'cancel'   => array(
				array(
					'id'      => 'cancel_enabled',
					'section' => 'cancel',
					'title'   => __( 'Let customers cancel', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'       => 'cancel_mode',
					'section'  => 'cancel',
					'title'    => __( 'Cancelling a paid order', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'With a request, the order waits as "Cancel requested" until you approve or decline it on the Requests screen. Instant cancellation refunds the payment at once through the payment method and puts the items back in stock. Payment methods that cannot refund automatically leave a "Manual refund needed" task for you.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'select',
					'options'  => array(
						'request' => __( 'Send me a request to approve', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'instant' => __( 'Cancel and refund at once', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					),
					'requires' => 'cancel_enabled',
				),
				array(
					'id'       => 'cancel_items',
					'section'  => 'cancel',
					'title'    => __( 'Cancel single items', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'Customers can cancel one item, or lower its quantity, instead of the whole order. Only those items are refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'checkbox',
					'requires' => 'cancel_enabled',
				),
				array(
					'id'       => 'cancel_unpaid',
					'section'  => 'cancel',
					'title'    => __( 'Unpaid orders cancel at once', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'Orders waiting for payment, unpaid bank transfer and cheque orders, and cash on delivery orders cancel without a request, because no money has to be returned. Their items go back in stock.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'checkbox',
					'requires' => 'cancel_enabled',
				),
				array(
					'id'       => 'reasons_mode',
					'section'  => 'reasons',
					'title'    => __( 'Ask for a reason', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'select',
					'options'  => array(
						'required' => __( 'Yes, a reason is required', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'optional' => __( 'Yes, but customers may skip it', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						'off'      => __( 'No', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					),
					'requires' => 'cancel_enabled',
				),
				array(
					'id'       => 'reasons',
					'section'  => 'reasons',
					'title'    => __( 'Reasons', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'One reason per line. The reason is saved on the order and counted in the summary.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'textarea',
					'requires' => 'cancel_enabled',
				),
				array(
					'id'       => 'reason_comment',
					'section'  => 'reasons',
					'title'    => __( 'Allow a comment', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'     => __( 'A text box where customers can explain in their own words.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'     => 'checkbox',
					'requires' => 'cancel_enabled',
				),
			),
			'changes'  => array(
				array(
					'id'      => 'edit_shipping',
					'section' => 'changes',
					'title'   => __( 'Shipping address and phone', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'The change is made at once when the shipping cost and tax stay the same. A new address that would change them is sent to you as a request.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'edit_billing',
					'section' => 'changes',
					'title'   => __( 'Billing address and phone', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'The billing email address can never be changed online.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'edit_variation',
					'section' => 'changes',
					'title'   => __( 'Size, colour and other options', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Customers can switch an item to another option of the same product that is in stock. Same price: nothing to pay. Higher price: they pay the difference. Lower price: the difference is refunded.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'edit_quantity',
					'section' => 'changes',
					'title'   => __( 'Quantities', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'More units: the customer pays the difference. Fewer units: the difference is refunded. Stock and the product\'s quantity rules are respected.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'edit_note',
					'section' => 'changes',
					'title'   => __( 'Order note', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'The delivery instructions or gift message written at checkout.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'all_good',
					'section' => 'changes',
					'title'   => __( '"All good" button', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Customers can confirm that nothing needs changing, which closes their time to change early. With the hold on, the order moves straight to Processing.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'pay_hours',
					'section' => 'pay',
					'title'   => __( 'Time to pay the difference (hours)', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'A change that costs more is applied once the customer pays the difference through the link we email them. Until then the order stays as it was. An unpaid link is cancelled after this time, or earlier when the customer\'s time to change the order ends.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'number',
					'min'     => 1,
					'max'     => 720,
				),
			),
			'products' => array(
				array(
					'id'      => 'no_change_cats',
					'section' => 'products',
					'title'   => __( 'No changes for these categories', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Items in these categories (and their subcategories) cannot be swapped or have their quantity changed, for example made-to-order or personalised products. Each product can also be marked on its own edit screen.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'product_cats',
				),
				array(
					'id'      => 'no_cancel_cats',
					'section' => 'products',
					'title'   => __( 'No cancellation for these categories', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Orders with an item from these categories cannot be cancelled online, for example final-sale items. Bundles, composite products, subscriptions, bookings and gift cards can never be changed online; their orders can still change the address.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'product_cats',
				),
			),
			'display'  => array(
				array(
					'id'      => 'show_thankyou',
					'section' => 'places',
					'title'   => __( 'Thank-you page', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Under the order details, on the classic and the block checkout. For a custom thank-you page or any other page, add the "Change or cancel order" block, the Elementor widget or the [wpdevart_ceo_order_actions] shortcode.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'show_account_list',
					'section' => 'places',
					'title'   => __( 'My Account order list', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'show_view_order',
					'section' => 'places',
					'title'   => __( 'My Account order page', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'show_email_link',
					'section' => 'places',
					'title'   => __( 'Link in the order emails', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'A "change or cancel" link in the processing, on-hold and order details emails (and in the pre-order confirmation of WpDevArt Pre-Orders), while changes are open. Guests use this link: it opens their order securely and stops working soon after the time to change or cancel ends (after 30 days for orders not paid yet, at the release for pre-orders).', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'show_countdown',
					'section' => 'places',
					'title'   => __( 'Show the time left', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'For example: "You can change or cancel this order for 47 min."', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
				array(
					'id'      => 'customer_notes',
					'section' => 'notes',
					'title'   => __( 'Tell customers what changed', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Each change adds a short note the customer sees on their order. Your own note with every detail is always added.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
			),
			'messages' => array(
				array(
					'id'      => 'label_change',
					'section' => 'buttons',
					'title'   => __( 'Change button', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'text',
				),
				array(
					'id'      => 'label_cancel',
					'section' => 'buttons',
					'title'   => __( 'Cancel button', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'text',
				),
				array(
					'id'      => 'msg_window',
					'section' => 'messages',
					'title'   => __( 'Time left', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_closed',
					'section' => 'messages',
					'title'   => __( 'Changes closed', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Shown on the order page after the time to change ends.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . ' ' . $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_contact',
					'section' => 'messages',
					'title'   => __( 'Change not possible online', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'Shown when a change cannot be made online, for example for a locked product.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) . ' ' . $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_request_sent',
					'section' => 'messages',
					'title'   => __( 'Request sent', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_cancelled',
					'section' => 'messages',
					'title'   => __( 'Order cancelled', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_changed',
					'section' => 'messages',
					'title'   => __( 'Order changed', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_pay',
					'section' => 'messages',
					'title'   => __( 'Difference to pay', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
				array(
					'id'      => 'msg_all_good',
					'section' => 'messages',
					'title'   => __( 'Order confirmed ("All good")', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => $text_hint,
					'type'    => 'message',
				),
			),
			'tools'    => array(
				array(
					'id'      => 'uninstall_cleanup',
					'section' => 'data',
					'title'   => __( 'Delete data on uninstall', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'desc'    => __( 'When the plugin is deleted, also delete its settings and summary. Notes and refunds on your orders always stay.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
					'type'    => 'checkbox',
				),
			),
			'premium'  => array(),
		);
	}
}
