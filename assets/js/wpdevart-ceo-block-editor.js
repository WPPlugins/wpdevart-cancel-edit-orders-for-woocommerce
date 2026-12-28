/**
 * WpDevArt: Cancel & Edit Orders for WooCommerce
 * Block editor: the "Change or cancel order" block (rendered on the server,
 * only for the order's customer; the editor shows a sample).
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var blockEditor = wp.blockEditor || {};
	var components = wp.components || {};
	var labels = window.wpdevartCeoBlock || {};

	function button( text ) {
		return el(
			'span',
			{ style: { display: 'inline-block', padding: '6px 14px', border: '1px solid currentColor', borderRadius: '4px', fontSize: '14px' } },
			text
		);
	}

	wp.blocks.registerBlockType( 'wpdevart-ceo/order-actions', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var useProps = blockEditor.useBlockProps ? blockEditor.useBlockProps( { className: 'wpdevart-ceo-block-placeholder' } ) : { className: 'wpdevart-ceo-block-placeholder' };

			var controls = blockEditor.InspectorControls && components.PanelBody ? el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'Order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) },
					el( components.TextControl, {
						type: 'number',
						label: __( 'Order ID', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						help: __( 'Leave empty to use the order of the page (thank-you and order pages, or a page whose link holds the order key), otherwise the customer\'s latest order that can still be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' ),
						value: attributes.orderId || '',
						onChange: function ( value ) {
							props.setAttributes( { orderId: parseInt( value, 10 ) || 0 } );
						}
					} )
				)
			) : null;

			return el(
				wp.element.Fragment,
				null,
				controls,
				el(
					'div',
					useProps,
					el(
						'div',
						{ style: { padding: '12px 16px', border: '1px solid rgba(0,0,0,0.12)', borderRadius: '6px', fontSize: '14px' } },
						el(
							'p',
							{ style: { display: 'flex', gap: '8px', alignItems: 'center', margin: '0 0 10px' } },
							// The storefront clock (Tabler Icons "clock", MIT): dashicons are not loaded in the editor frame.
							el(
								'svg',
								{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 20, height: 20, fill: 'none', stroke: 'currentColor', strokeWidth: 1.75, strokeLinecap: 'round', strokeLinejoin: 'round', 'aria-hidden': 'true', focusable: 'false', style: { flex: '0 0 auto' } },
								el( 'circle', { cx: 12, cy: 12, r: 9 } ),
								el( 'polyline', { points: '12 7 12 12 15 15' } )
							),
							el( 'span', null, __( 'You can change or cancel this order for 45 min.', 'wpdevart-cancel-edit-orders-for-woocommerce' ) )
						),
						el(
							'p',
							{ style: { display: 'flex', flexWrap: 'wrap', gap: '8px', margin: '0 0 10px' } },
							button( labels.change || __( 'Change order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) ),
							button( labels.cancel || __( 'Cancel order', 'wpdevart-cancel-edit-orders-for-woocommerce' ) )
						),
						el(
							'p',
							{ style: { margin: 0, fontSize: '12px', opacity: 0.7 } },
							__( 'Sample. Customers see this only for their own order, while it can still be changed.', 'wpdevart-cancel-edit-orders-for-woocommerce' )
						)
					)
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
