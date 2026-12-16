/**
 * Zealot Cashback Rewards: "Use my cashback" panel for the Cart and Checkout blocks.
 *
 * Plain JavaScript on purpose (no build step): it only uses globals that the
 * blocks already load (wp.element, wp.plugins, wp.data, wc.blocksCheckout,
 * wc.wcSettings). All amounts and formatting come from the server, through the
 * "zealot-cashback" extension data on the Store API cart.
 */
( function () {
	'use strict';

	if ( ! window.wp || ! window.wc || ! window.wc.blocksCheckout ) {
		return;
	}

	var el = window.wp.element.createElement;
	var useState = window.wp.element.useState;
	var useSelect = window.wp.data.useSelect;
	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;
	var checkout = window.wc.blocksCheckout;
	var NS = 'zealot-cashback';
	var TD = 'zealot-cashback-rewards-for-woocommerce';
	var settings = ( window.wc.wcSettings && window.wc.wcSettings.getSetting( NS + '_data', {} ) ) || {};
	var CODE = settings.code || 'cashback';
	var LABEL = settings.label || __( 'Cashback', TD );

	/**
	 * Guests get "Log in" and "create an account" as links that bring them back
	 * to this page (cart or checkout) once they are logged in.
	 */
	function guestMessage( data ) {
		var interpolate = window.wp.element.createInterpolateElement;
		if ( ! data.guest_template || ! data.link_base || ! interpolate ) {
			return data.earn_message;
		}
		var back = document.querySelector( '.wp-block-woocommerce-checkout' ) ? 'checkout' : 'cart';
		var href = function ( to ) {
			return data.link_base + '&to=' + to + '&return=' + back;
		};
		try {
			return interpolate( data.guest_template, {
				login: el( 'a', { href: href( 'login' ) } ),
				register: el( 'a', { href: href( 'register' ) } ),
			} );
		} catch ( e ) {
			return data.earn_message;
		}
	}

	function Panel() {
		var data = useSelect( function ( select ) {
			var cart = select( 'wc/store/cart' ).getCartData();
			return cart && cart.extensions ? cart.extensions[ NS ] : null;
		}, [] );

		var valueState = useState( '' );
		var busyState = useState( false );
		var errorState = useState( '' );
		var value = valueState[ 0 ], setValue = valueState[ 1 ];
		var busy = busyState[ 0 ], setBusy = busyState[ 1 ];
		var error = errorState[ 0 ], setError = errorState[ 1 ];

		if ( ! data || ! data.enabled ) {
			return null;
		}
		var canSpend = data.logged_in && ( data.available > 0 || data.applied > 0 );
		if ( ! canSpend && ! data.earn_message ) {
			return null;
		}
		if ( ! canSpend ) {
			return el( 'div', { className: 'wpz-cr-panel wpz-cr-panel--earn wc-block-components-totals-wrapper' },
				el( 'p', { className: 'wpz-cr-panel__earn', style: { marginTop: 0 } }, guestMessage( data ) )
			);
		}

		function send( payload ) {
			setBusy( true );
			setError( '' );
			checkout
				.extensionCartUpdate( { namespace: NS, data: payload } )
				.then( function () {
					setValue( '' );
				} )
				.catch( function ( e ) {
					setError( ( e && e.message ) || __( 'Something went wrong. Please try again.', TD ) );
				} )
				.finally( function () {
					setBusy( false );
				} );
		}

		var children = [
			el( 'div', { key: 'title', className: 'wpz-cr-panel__title' }, LABEL ),
		];

		if ( data.applied > 0 ) {
			children.push(
				el( 'div', { key: 'using', className: 'wpz-cr-panel__using' },
					el( 'span', null, sprintf( /* translators: 1: amount used, 2: balance */ __( 'Using %1$s of your %2$s.', TD ), data.applied_formatted, data.available_formatted ) ),
					el( 'button', {
						type: 'button',
						className: 'wpz-cr-btn wpz-cr-btn--secondary wpz-cr-btn--small wpz-cr-panel__remove',
						disabled: busy,
						onClick: function () { send( { action: 'remove' } ); },
					}, __( 'Remove', TD ) )
				)
			);
		} else {
			children.push(
				el( 'p', { key: 'have' },
					sprintf( /* translators: %s: balance */ __( 'You have %s available.', TD ), data.available_formatted )
				)
			);
			if ( data.max > 0 ) {
				children.push(
					el( 'form', {
						key: 'form',
						className: 'wpz-cr-panel__form',
						onSubmit: function ( e ) {
							e.preventDefault();
							if ( value.trim() ) {
								send( { action: 'set', amount: value } );
							}
						},
					},
						el( 'label', { htmlFor: 'wpz-cr-amount', className: 'screen-reader-text' }, __( 'Cashback to use', TD ) ),
						el( 'input', {
							id: 'wpz-cr-amount',
							className: 'wpz-cr-panel__input',
							type: 'text',
							inputMode: 'decimal',
							autoComplete: 'off',
							placeholder: data.max_decimal,
							value: value,
							disabled: busy,
							onChange: function ( e ) { setValue( e.target.value ); },
						} ),
						el( 'button', { type: 'submit', className: 'wpz-cr-btn wpz-cr-btn--primary wc-block-components-button wp-element-button', disabled: busy || ! value.trim() }, __( 'Use', TD ) ),
						el( 'button', {
							type: 'button',
							className: 'wpz-cr-btn wpz-cr-btn--secondary wpz-cr-btn--block wpz-cr-panel__all',
							disabled: busy,
							onClick: function () { send( { action: 'all' } ); },
						}, sprintf( /* translators: %s: amount */ __( 'Use all %s', TD ), data.max_formatted ) )
					)
				);
			} else if ( data.message ) {
				children.push( el( 'p', { key: 'msg' }, data.message ) );
			}
		}

		if ( data.earn_message ) {
			children.push( el( 'p', { key: 'earn', className: 'wpz-cr-panel__earn' }, data.earn_message ) );
		}

		if ( error ) {
			children.push( el( 'p', { key: 'err', role: 'alert', className: 'wpz-cr-panel__error' }, error ) );
		}

		return el( 'div', { className: 'wpz-cr-panel wc-block-components-totals-wrapper' }, children );
	}

	window.wp.plugins.registerPlugin( 'zealot-cashback', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( checkout.ExperimentalOrderMeta, null, el( Panel ) );
		},
	} );

	// Show "Cashback" instead of the coupon code, and no coupon notices for it.
	if ( checkout.registerCheckoutFilters ) {
		checkout.registerCheckoutFilters( NS, {
			coupons: function ( coupons ) {
				return ( coupons || [] ).map( function ( c ) {
					return c && c.code === CODE ? Object.assign( {}, c, { label: LABEL } ) : c;
				} );
			},
			showApplyCouponNotice: function ( value, extensions, args ) {
				return args && args.couponCode === CODE ? false : value;
			},
			showRemoveCouponNotice: function ( value, extensions, args ) {
				return args && args.couponCode === CODE ? false : value;
			},
		} );
	}
} )();
