/**
 * HayBTech — Cart/Checkout Blocks integration.
 *
 * Vanilla JS (no build step) using globals exposed by WooCommerce Blocks:
 *   - wc.wcBlocksRegistry.registerPaymentMethod
 *   - wc.wcSettings.getSetting
 *   - wp.element.createElement
 *   - wp.htmlEntities.decodeEntities
 *   - wp.i18n.__
 */
( function ( wc, wp ) {
	const { registerPaymentMethod } = wc.wcBlocksRegistry;
	const { getSetting }            = wc.wcSettings;
	const { createElement }         = wp.element;
	const { decodeEntities }        = wp.htmlEntities;
	const { __ }                    = wp.i18n;

	const settings = getSetting( 'haybtech_data', {} );
	const label    = decodeEntities( settings.title || __( 'Mobile Money', 'haybtech-gateway' ) );
	const icons    = Array.isArray( settings.icons ) ? settings.icons : [];

	/**
	 * Render the operator chips (Wave / Orange Money / Yas) as a row of
	 * <img> elements. WC Blocks gives us full control over the Label
	 * component, so we wrap the standard PaymentMethodLabel and append
	 * the chips next to it.
	 */
	const renderIcons = () => {
		if ( ! icons.length ) {
			return null;
		}

		return createElement(
			'span',
			{
				className: 'haybtech-gw-chips',
				style: {
					display: 'inline-flex',
					alignItems: 'center',
					gap: '6px',
					marginLeft: '8px',
					verticalAlign: 'middle',
				},
			},
			icons.map( ( icon, index ) =>
				createElement( 'img', {
					key: index,
					src: icon.src,
					alt: icon.alt || '',
					style: {
						height: '24px',
						width: '24px',
						borderRadius: '4px',
						background: '#fff',
						padding: '2px',
						objectFit: 'contain',
						boxShadow: '0 1px 2px rgba(15, 23, 42, 0.12)',
					},
				} )
			)
		);
	};

	const Label = ( props ) => {
		const { PaymentMethodLabel } = props.components;
		return createElement(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', flexWrap: 'wrap' } },
			createElement( PaymentMethodLabel, { text: label } ),
			renderIcons()
		);
	};

	const Content = () => {
		return createElement(
			'div',
			null,
			decodeEntities(
				settings.description ||
				__( 'Vous serez redirigé vers HayBTech pour finaliser votre paiement.', 'haybtech-gateway' )
			)
		);
	};

	registerPaymentMethod( {
		name: 'haybtech',
		label: createElement( Label ),
		ariaLabel: label,
		canMakePayment: () => true,
		content: createElement( Content ),
		edit: createElement( Content ),
		supports: {
			features: settings.supports || [ 'products', 'refunds' ],
		},
	} );
} )( window.wc, window.wp );
