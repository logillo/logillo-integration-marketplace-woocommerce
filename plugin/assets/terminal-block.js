/**
 * The parcel terminal list in the checkout block: under the shipping options,
 * for each package shipping by a Logillo parcel terminal method, the
 * network's terminals that take the cart, with a search box. A pick is sent
 * to the cart (extensionCartUpdate, namespace "logillo"); the cart then says
 * whether Logillo delivers there. The picks also travel with the order itself
 * (checkout extension data), so a pick another cart request overtook still
 * reaches it.
 */
( function ( wp, wc ) {
	if ( ! wp || ! wc || ! wc.blocksCheckout || ! wp.plugins ) {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useSelect = wp.data.useSelect;
	var checkout = wc.blocksCheckout;
	var settings = ( wc.wcSettings && wc.wcSettings.getSetting( 'logillo-terminal_data', {} ) ) || {};
	var labels = settings.labels || {};

	var picked = {};
	function remember( index, pointId ) {
		picked[ index ] = pointId || '';
		var store = wp.data.dispatch( 'wc/store/checkout' );
		if ( store && store.setExtensionData ) {
			store.setExtensionData( 'logillo', { points: Object.assign( {}, picked ) }, true );
		}
	}

	function describe( point ) {
		return [ point.name, point.street, point.city ].filter( Boolean ).join( ', ' );
	}

	function PackageTerminals( props ) {
		var pkg = props.pkg;
		var loaded = useState( null );
		var points = loaded[ 0 ];
		var setPoints = loaded[ 1 ];
		var typed = useState( '' );
		var filter = typed[ 0 ];
		var setFilter = typed[ 1 ];

		useEffect(
			function () {
				remember( pkg.index, pkg.point );
			},
			[ pkg.index, pkg.point ]
		);

		useEffect(
			function () {
				setPoints( null );
				window
					.fetch( settings.ajaxUrl + '?action=logillo_terminals&package=' + encodeURIComponent( pkg.index ), { credentials: 'same-origin' } )
					.then( function ( response ) {
						return response.json();
					} )
					.then( function ( body ) {
						setPoints( body && body.points ? body.points : [] );
					} )
					.catch( function () {
						setPoints( [] );
					} );
			},
			[ pkg.index, pkg.signature ]
		);

		if ( null === points ) {
			return el( 'p', { className: 'logillo-terminal-loading' }, labels.load );
		}

		var words = filter.toLowerCase().split( /\s+/ ).filter( Boolean );
		var shown = points.filter( function ( point ) {
			var text = describe( point ).toLowerCase();
			return point.id === pkg.point || words.every( function ( word ) {
				return text.indexOf( word ) !== -1;
			} );
		} );
		var cities = [];
		var byCity = {};
		shown.forEach( function ( point ) {
			if ( ! byCity[ point.city ] ) {
				byCity[ point.city ] = [];
				cities.push( point.city );
			}
			byCity[ point.city ].push( point );
		} );

		return el(
			'div',
			{ className: 'logillo-terminal', style: { marginTop: '12px' } },
			el( 'input', {
				type: 'search',
				className: 'logillo-terminal-filter',
				placeholder: labels.filter,
				value: filter,
				onChange: function ( event ) {
					setFilter( event.target.value );
				},
				style: { width: '100%', marginBottom: '8px', padding: '8px', boxSizing: 'border-box' },
			} ),
			el(
				'select',
				{
					className: 'logillo-terminal-select',
					value: pkg.point || '',
					'aria-label': labels.choose,
					onChange: function ( event ) {
						remember( pkg.index, event.target.value );
						checkout.extensionCartUpdate( { namespace: 'logillo', data: { package: pkg.index, point: event.target.value } } );
					},
					style: { width: '100%', padding: '8px', boxSizing: 'border-box' },
				},
				el( 'option', { value: '' }, shown.length ? labels.choose : labels.none ),
				cities.map( function ( city ) {
					return el(
						'optgroup',
						{ key: city, label: city },
						byCity[ city ].map( function ( point ) {
							return el( 'option', { key: point.id, value: point.id }, describe( point ) );
						} )
					);
				} )
			),
			pkg.problem ? el( 'p', { className: 'logillo-terminal-problem', role: 'alert', style: { color: '#b81c23', marginTop: '8px' } }, pkg.problem ) : null
		);
	}

	function Terminals() {
		var data = useSelect( function ( select ) {
			var cart = select( 'wc/store/cart' ).getCartData();
			return cart && cart.extensions && cart.extensions.logillo ? cart.extensions.logillo : null;
		}, [] );
		var packages = data && data.packages ? data.packages : [];
		if ( ! packages.length ) {
			return null;
		}
		return el(
			'div',
			{ className: 'logillo-terminals' },
			packages.map( function ( pkg ) {
				return el( PackageTerminals, { key: pkg.index + ':' + pkg.network, pkg: pkg } );
			} )
		);
	}

	wp.plugins.registerPlugin( 'logillo-terminals', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( checkout.ExperimentalOrderShippingPackages, null, el( Terminals ) );
		},
	} );
}( window.wp, window.wc ) );
