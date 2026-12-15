/**
 * The parcel terminal list in the checkout block: under the shipping options,
 * for each package shipping by a Logillo parcel terminal method, the
 * network's terminals that take the cart, in one box to search and pick. A pick is sent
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
	var useRef = wp.element.useRef;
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

	var SHOWN = 100;

	function border( share ) {
		return 'color-mix(in srgb, currentColor ' + share + '%, transparent)';
	}

	/**
	 * One box to search and pick a terminal: typing narrows the list under it
	 * (grouped by city), arrow keys and Enter or a click pick one, and the
	 * box then shows the pick. The WAI-ARIA combobox pattern with a listbox.
	 */
	function PackageTerminals( props ) {
		var pkg = props.pkg;
		var id = 'logillo-terminal-' + pkg.index;
		var loaded = useState( null );
		var points = loaded[ 0 ];
		var setPoints = loaded[ 1 ];
		var typed = useState( '' );
		var query = typed[ 0 ];
		var setQuery = typed[ 1 ];
		var opened = useState( false );
		var open = opened[ 0 ];
		var setOpen = opened[ 1 ];
		var marked = useState( -1 );
		var active = marked[ 0 ];
		var setActive = marked[ 1 ];
		var list = useRef( null );
		// The pick shows at once; the cart confirms it a moment later.
		var picking = useState( null );
		var pending = picking[ 0 ];
		var setPending = picking[ 1 ];

		useEffect(
			function () {
				remember( pkg.index, pkg.point );
				setPending( null );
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

		useEffect(
			function () {
				var option = active >= 0 && list.current ? list.current.querySelector( '#' + id + '-' + active ) : null;
				if ( option && option.scrollIntoView ) {
					option.scrollIntoView( { block: 'nearest' } );
				}
			},
			[ active, open ]
		);

		if ( null === points ) {
			return el( 'p', { className: 'logillo-terminal-loading' }, labels.load );
		}

		var current = pending || pkg.point;
		var chosen = null;
		points.forEach( function ( point ) {
			if ( point.id === current ) {
				chosen = point;
			}
		} );
		var words = query.toLowerCase().split( /\s+/ ).filter( Boolean );
		var found = points.filter( function ( point ) {
			var text = describe( point ).toLowerCase();
			return words.every( function ( word ) {
				return text.indexOf( word ) !== -1;
			} );
		} );
		// Terminals in a town the search names come first: "Tallinn" lists
		// Tallinn's before those on a Tallinna street elsewhere.
		var inTown = found.filter( function ( point ) {
			var city = String( point.city || '' ).toLowerCase();
			return words.some( function ( word ) {
				return city.indexOf( word ) === 0;
			} );
		} );
		var matches = inTown.concat(
			found.filter( function ( point ) {
				return inTown.indexOf( point ) === -1;
			} )
		);
		var shown = matches.slice( 0, SHOWN );
		var cities = [];
		var byCity = {};
		shown.forEach( function ( point, index ) {
			if ( ! byCity[ point.city ] ) {
				byCity[ point.city ] = [];
				cities.push( point.city );
			}
			byCity[ point.city ].push( { point: point, index: index } );
		} );

		function pick( point ) {
			setOpen( false );
			setQuery( '' );
			setActive( -1 );
			if ( point.id === current ) {
				return;
			}
			setPending( point.id );
			remember( pkg.index, point.id );
			checkout.extensionCartUpdate( { namespace: 'logillo', data: { package: pkg.index, point: point.id } } );
		}

		function show() {
			if ( ! open ) {
				setOpen( true );
				setActive( -1 );
			}
		}

		function close() {
			setOpen( false );
			setQuery( '' );
			setActive( -1 );
		}

		function onKeyDown( event ) {
			if ( 'ArrowDown' === event.key ) {
				event.preventDefault();
				if ( ! open ) {
					show();
				}
				setActive( Math.min( active + 1, shown.length - 1 ) );
			} else if ( 'ArrowUp' === event.key ) {
				event.preventDefault();
				setActive( Math.max( active - 1, 0 ) );
			} else if ( 'Enter' === event.key ) {
				if ( open ) {
					event.preventDefault();
					if ( shown[ active ] ) {
						pick( shown[ active ] );
					} else if ( 1 === shown.length ) {
						pick( shown[ 0 ] );
					}
				}
			} else if ( 'Escape' === event.key ) {
				if ( open ) {
					event.preventDefault();
					close();
				}
			}
		}

		var listbox = el(
			'div',
			{
				id: id + '-list',
				ref: list,
				role: 'listbox',
				'aria-label': labels.choose,
				style: {
					maxHeight: '280px',
					overflowY: 'auto',
					marginTop: '4px',
					border: '1px solid ' + border( 30 ),
					borderRadius: '4px',
				},
			},
			cities.map( function ( city ) {
				return el(
					'div',
					{ key: city, role: 'group', 'aria-label': city },
					el( 'div', { role: 'presentation', style: { padding: '8px 12px 4px', fontSize: '0.8em', fontWeight: 600, opacity: 0.7 } }, city ),
					byCity[ city ].map( function ( item ) {
						var point = item.point;
						var selected = point.id === current;
						return el(
							'div',
							{
								key: point.id,
								id: id + '-' + item.index,
								role: 'option',
								'aria-selected': selected,
								onMouseDown: function ( event ) {
									event.preventDefault();
									pick( point );
								},
								onMouseEnter: function () {
									setActive( item.index );
								},
								style: {
									padding: '8px 12px',
									cursor: 'pointer',
									fontWeight: selected ? 600 : 'inherit',
									background: item.index === active ? border( 12 ) : 'transparent',
								},
							},
							describe( point )
						);
					} )
				);
			} )
		);
		var more = matches.length - shown.length;

		return el(
			'div',
			{ className: 'logillo-terminal', style: { marginTop: '12px' } },
			el(
				'div',
				{ style: { position: 'relative' } },
				el( 'input', {
					type: 'text',
					className: 'logillo-terminal-input',
					role: 'combobox',
					autoComplete: 'off',
					'aria-label': labels.choose,
					'aria-autocomplete': 'list',
					'aria-expanded': open,
					'aria-controls': id + '-list',
					'aria-activedescendant': open && shown[ active ] ? id + '-' + active : undefined,
					placeholder: open && chosen ? describe( chosen ) : labels.filter,
					value: open ? query : chosen ? describe( chosen ) : '',
					onFocus: show,
					onClick: show,
					onBlur: close,
					onKeyDown: onKeyDown,
					onChange: function ( event ) {
						setQuery( event.target.value );
						setOpen( true );
						setActive( -1 );
					},
					style: {
						width: '100%',
						padding: '12px 40px 12px 12px',
						boxSizing: 'border-box',
						font: 'inherit',
						color: 'inherit',
						background: 'transparent',
						border: '1px solid ' + border( 45 ),
						borderRadius: '4px',
					},
				} ),
				el(
					'span',
					{
						'aria-hidden': true,
						style: {
							position: 'absolute',
							right: '14px',
							top: '50%',
							transform: 'translateY(-50%)' + ( open ? ' rotate(180deg)' : '' ),
							pointerEvents: 'none',
							fontSize: '0.75em',
							opacity: 0.6,
						},
					},
					'▼'
				)
			),
			open && shown.length ? listbox : null,
			open && ! shown.length ? el( 'p', { role: 'status', style: { margin: '4px 0 0', padding: '8px 12px', opacity: 0.7 } }, labels.none ) : null,
			open && more > 0 ? el( 'p', { style: { margin: '4px 0 0', fontSize: '0.85em', opacity: 0.7 } }, String( labels.more || '' ).replace( '%d', more ) ) : null,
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
