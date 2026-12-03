<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\PointLimits;
use Logillo\Marketplace\TerminalCheck;

defined( 'ABSPATH' ) || exit;

/**
 * The parcel terminal a customer picks at checkout, in the classic checkout
 * and in the checkout block: the network's terminals in the customer's
 * country that take the cart's parcels, a check that Logillo delivers to the
 * one picked, and the pick kept on the order's shipping line.
 *
 * The pick lives in the customer's session, per shipping package. Checking a
 * terminal prices the delivery to it; the quote found is kept with the pick,
 * so booking takes it while it holds.
 */
final class TerminalCheckout {
	const PICKS  = 'logillo_terminal_picks';
	const CHECKS = 'logillo_terminal_checks';
	const FIELD  = 'logillo_terminal';

	public static function register() {
		// Classic checkout.
		add_action( 'woocommerce_after_shipping_rate', array( self::class, 'render_classic' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_order_review', array( self::class, 'pick_from_review' ) );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_classic' ), 10, 2 );
		// Both checkouts write the order's shipping lines through this hook.
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( self::class, 'keep_on_line' ), 10, 4 );
		// Checkout block.
		add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_store_api' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( self::class, 'register_block_script' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'validate_block' ), 10, 2 );
		add_action( 'wp_ajax_logillo_terminals', array( self::class, 'ajax_terminals' ) );
		// Where the customer collects the parcel: on their order page and in
		// the order emails.
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'show_on_order_page' ) );
		add_action( 'woocommerce_email_order_meta', array( self::class, 'show_in_email' ), 15, 3 );
		add_action( 'wp_ajax_nopriv_logillo_terminals', array( self::class, 'ajax_terminals' ) );
	}

	// ---- what the customer chose ------------------------------------------------

	/**
	 * The cart's packages shipping by a parcel terminal method: index =>
	 * package, network key, country, the parcels and the terminal picked.
	 */
	public static function terminal_packages() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->shipping() ) {
			return array();
		}
		$chosen   = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$picks    = (array) WC()->session->get( self::PICKS, array() );
		$settings = Settings::get();
		$out      = array();
		foreach ( WC()->shipping()->get_packages() as $index => $package ) {
			$rate_id = isset( $chosen[ $index ] ) ? (string) $chosen[ $index ] : '';
			$rate    = isset( $package['rates'][ $rate_id ] ) ? $package['rates'][ $rate_id ] : null;
			if ( ! $rate instanceof \WC_Shipping_Rate || TerminalMethod::ID !== $rate->get_method_id() ) {
				continue;
			}
			$meta          = $rate->get_meta_data();
			$out[ $index ] = array(
				'package'  => $package,
				'network'  => isset( $meta['_logillo_network'] ) ? (string) $meta['_logillo_network'] : '',
				'country'  => isset( $meta['_logillo_country'] ) ? (string) $meta['_logillo_country'] : '',
				'packages' => Quoter::packages_for_package( $package, $settings ),
				'point'    => isset( $picks[ $index ] ) ? (string) $picks[ $index ] : '',
			);
		}
		return $out;
	}

	/** Keeps a pick for a package, '' to clear it. */
	public static function pick( $index, $point_id ) {
		$picks           = (array) WC()->session->get( self::PICKS, array() );
		$picks[ $index ] = sanitize_text_field( (string) $point_id );
		WC()->session->set( self::PICKS, $picks );
	}

	/**
	 * Whether Logillo delivers to the terminal picked for a package: the
	 * check's status, its quote when available. A check is kept for the
	 * terminal and parcels it was made for, so the next checkout update does
	 * not price again.
	 */
	public static function check( array $chosen ) {
		$point = '' !== $chosen['point'] ? Terminals::point( $chosen['country'], $chosen['network'], $chosen['point'] ) : null;
		if ( ! $point ) {
			return array( 'status' => 'none' );
		}
		if ( ! PointLimits::fits( $point, $chosen['packages'] ) ) {
			return array( 'status' => TerminalCheck::UNAVAILABLE );
		}
		$signature = md5( wp_json_encode( array( $point['id'], $chosen['packages'], Quoter::collection_date( Settings::get() )->format( 'Y-m-d' ) ) ) );
		$checks    = (array) WC()->session->get( self::CHECKS, array() );
		if ( isset( $checks[ $signature ] ) && TerminalCheck::PENDING !== $checks[ $signature ]['status'] ) {
			return $checks[ $signature ];
		}
		$settings = Settings::get();
		$request  = Quoter::request_for_package( $chosen['package'], $settings, (string) $point['placeId'] );
		if ( ! $request ) {
			return array( 'status' => TerminalCheck::UNAVAILABLE );
		}
		$result               = TerminalCheck::run( Quoter::search(), $request, (string) $point['id'], get_woocommerce_currency(), max( 3, (int) $settings['quote_timeout'] ) );
		$checks[ $signature ] = $result;
		WC()->session->set( self::CHECKS, array_slice( $checks, -20, null, true ) );
		return $result;
	}

	/** What a customer is told about a package's pick; '' when nothing is wrong. */
	public static function problem( array $chosen ) {
		$check = self::check( $chosen );
		if ( 'none' === $check['status'] ) {
			return __( 'Choose a parcel terminal.', 'logillo-shipping' );
		}
		if ( TerminalCheck::UNAVAILABLE === $check['status'] ) {
			return __( 'This parcel terminal cannot take your order. Choose another one.', 'logillo-shipping' );
		}
		return '';
	}

	// ---- classic checkout ---------------------------------------------------------

	/** The terminal list under the chosen parcel terminal rate. */
	public static function render_classic( $rate, $index ) {
		if ( ! $rate instanceof \WC_Shipping_Rate || TerminalMethod::ID !== $rate->get_method_id() || ! is_checkout() ) {
			return;
		}
		$packages = self::terminal_packages();
		$chosen   = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		if ( ! isset( $packages[ $index ], $chosen[ $index ] ) || (string) $chosen[ $index ] !== $rate->get_id() ) {
			return;
		}
		$chosen  = $packages[ $index ];
		$points  = Terminals::fitting( $chosen['country'], $chosen['network'], $chosen['packages'] );
		$by_city = array();
		foreach ( $points as $point ) {
			$by_city[ (string) $point['city'] ][] = $point;
		}
		echo '<div class="logillo-terminal"><select name="' . esc_attr( self::FIELD . '[' . $index . ']' ) . '" class="logillo-terminal-select" style="width:100%;max-width:100%">';
		echo '<option value="">' . esc_html__( 'Choose a parcel terminal', 'logillo-shipping' ) . '</option>';
		foreach ( $by_city as $city => $city_points ) {
			echo '<optgroup label="' . esc_attr( $city ) . '">';
			foreach ( $city_points as $point ) {
				echo '<option value="' . esc_attr( $point['id'] ) . '"' . selected( $chosen['point'], (string) $point['id'], false ) . '>' . esc_html( Terminals::describe( $point ) ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select>';
		if ( '' !== $chosen['point'] ) {
			$problem = self::problem( $chosen );
			if ( '' !== $problem ) {
				echo '<p class="logillo-terminal-problem" style="color:#b81c23">' . esc_html( $problem ) . '</p>';
			}
		}
		echo '</div>';
		self::classic_script();
	}

	private static function classic_script() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<script>
		( function ( $ ) {
			if ( ! $ ) { return; }
			var init = function () {
				$( '.logillo-terminal-select' ).each( function () {
					if ( $.fn.selectWoo && ! $( this ).hasClass( 'select2-hidden-accessible' ) ) {
						$( this ).selectWoo( { width: '100%' } );
					}
				} );
			};
			$( document.body ).on( 'updated_checkout', init );
			$( document.body ).on( 'change', '.logillo-terminal-select', function () {
				$( document.body ).trigger( 'update_checkout' );
			} );
			init();
		}( window.jQuery ) );
		</script>
		<?php
	}

	/** Keeps the terminals posted with a checkout update. */
	public static function pick_from_review( $post_data ) {
		parse_str( (string) $post_data, $posted );
		if ( isset( $posted[ self::FIELD ] ) && is_array( $posted[ self::FIELD ] ) ) {
			foreach ( $posted[ self::FIELD ] as $index => $point_id ) {
				self::pick( (int) $index, $point_id );
			}
		}
	}

	public static function validate_classic( $data, $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the checkout nonce.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array();
		foreach ( $posted as $index => $point_id ) {
			self::pick( (int) $index, $point_id );
		}
		foreach ( self::validation_errors( isset( $data['billing_phone'] ) ? (string) $data['billing_phone'] : '', isset( $data['shipping_phone'] ) ? (string) $data['shipping_phone'] : '' ) as $message ) {
			$errors->add( 'logillo_terminal', $message );
		}
	}

	/** What stops an order shipping to parcel terminals. */
	private static function validation_errors( $billing_phone, $shipping_phone ) {
		$errors   = array();
		$packages = self::terminal_packages();
		foreach ( $packages as $chosen ) {
			$problem = self::problem( $chosen );
			if ( '' !== $problem ) {
				$errors[] = $problem;
			}
		}
		if ( $packages && '' === trim( $billing_phone ) && '' === trim( $shipping_phone ) ) {
			$errors[] = __( 'A phone number is needed for delivery to a parcel terminal: the terminal sends its code to it.', 'logillo-shipping' );
		}
		return array_unique( $errors );
	}

	// ---- the order --------------------------------------------------------------

	/**
	 * Writes the terminal onto the order's shipping line: shown to the shop
	 * and the customer as "Parcel terminal", with its ids and the checked
	 * quote kept for booking.
	 */
	public static function keep_on_line( $item, $package_key, $package, $order ) {
		if ( ! $item instanceof \WC_Order_Item_Shipping || TerminalMethod::ID !== $item->get_method_id() ) {
			return;
		}
		$packages = self::terminal_packages();
		if ( isset( $packages[ $package_key ] ) ) {
			self::write_line( $item, $packages[ $package_key ] );
		}
	}

	/**
	 * Writes a package's pick onto its shipping line, replacing what the line
	 * held: a draft order kept from an earlier attempt carries the pick of
	 * then.
	 */
	private static function write_line( \WC_Order_Item_Shipping $item, array $chosen ) {
		$keys = array( __( 'Parcel terminal', 'logillo-shipping' ), '_logillo_point_id', '_logillo_place_id', '_logillo_quote_id', '_logillo_pricing_id', '_logillo_pickup_date', '_logillo_valid_until', '_logillo_pickup_mode', '_logillo_service_id', '_logillo_tier', '_logillo_sell_price', '_logillo_currency' );
		foreach ( $keys as $key ) {
			$item->delete_meta_data( $key );
		}
		$point = '' !== $chosen['point'] ? Terminals::point( $chosen['country'], $chosen['network'], $chosen['point'] ) : null;
		if ( ! $point ) {
			return;
		}
		$item->add_meta_data( __( 'Parcel terminal', 'logillo-shipping' ), Terminals::describe( $point ), true );
		$item->add_meta_data( '_logillo_point_id', (string) $point['id'], true );
		$item->add_meta_data( '_logillo_place_id', (string) $point['placeId'], true );
		$check = self::check( $chosen );
		$meta  = TerminalCheck::AVAILABLE === $check['status'] ? Quoter::line_meta( $check['quote'], $check['pricingId'], $check['pickupDate'] ) : array();
		foreach ( $meta as $key => $value ) {
			$item->add_meta_data( $key, $value, true );
		}
	}

	/** The terminals an order ships to, as they read to the customer. */
	public static function order_terminals( $order ) {
		$out = array();
		if ( ! $order instanceof \WC_Order ) {
			return $out;
		}
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( TerminalMethod::ID !== $item->get_method_id() ) {
				continue;
			}
			$terminal = (string) $item->get_meta( __( 'Parcel terminal', 'logillo-shipping' ) );
			if ( '' !== $terminal ) {
				$out[] = $terminal;
			}
		}
		return $out;
	}

	public static function show_on_order_page( $order ) {
		foreach ( self::order_terminals( $order ) as $terminal ) {
			echo '<p class="logillo-order-terminal"><strong>' . esc_html__( 'Parcel terminal:', 'logillo-shipping' ) . '</strong> ' . esc_html( $terminal ) . '</p>';
		}
	}

	public static function show_in_email( $order, $sent_to_admin, $plain_text = false ) {
		foreach ( self::order_terminals( $order ) as $terminal ) {
			if ( $plain_text ) {
				echo "\n" . esc_html__( 'Parcel terminal:', 'logillo-shipping' ) . ' ' . esc_html( $terminal ) . "\n";
			} else {
				echo '<p><strong>' . esc_html__( 'Parcel terminal:', 'logillo-shipping' ) . '</strong> ' . esc_html( $terminal ) . '</p>';
			}
		}
	}

	// ---- checkout block -----------------------------------------------------------

	/** The cart's terminal packages for the block, and its updates of a pick. */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'logillo',
				'data_callback'   => array( self::class, 'block_data' ),
				'schema_callback' => static function () {
					return array(
						'packages' => array(
							'description' => 'The packages shipping to a parcel terminal.',
							'type'        => 'array',
							'readonly'    => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
		// The checkout block sends the picks with the order itself: a pick made
		// while another cart request was in flight may not have reached the
		// session.
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
				'namespace'       => 'logillo',
				'schema_callback' => static function () {
					return array(
						'points' => array(
							'description' => 'The parcel terminal picked per shipping package.',
							'type'        => 'object',
							'context'     => array( 'view', 'edit' ),
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'logillo',
				'callback'  => static function ( $data ) {
					if ( isset( $data['package'], $data['point'] ) ) {
						self::pick( (int) $data['package'], (string) $data['point'] );
					}
				},
			)
		);
	}

	public static function block_data() {
		$out = array();
		foreach ( self::terminal_packages() as $index => $chosen ) {
			$out[] = array(
				'index'     => (int) $index,
				'network'   => $chosen['network'],
				'country'   => $chosen['country'],
				'point'     => $chosen['point'],
				'signature' => md5( wp_json_encode( array( $chosen['country'], $chosen['network'], $chosen['packages'] ) ) ),
				'problem'   => '' !== $chosen['point'] ? self::problem( $chosen ) : '',
			);
		}
		return array( 'packages' => $out );
	}

	/** The terminals a package may go to, for the block's list. */
	public static function ajax_terminals() {
		$index = isset( $_GET['package'] ) ? absint( $_GET['package'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the customer's own cart.
		// An ajax request has not priced the cart's shipping yet.
		if ( WC()->cart && ! WC()->shipping()->get_packages() ) {
			WC()->cart->calculate_totals();
		}
		$packages = self::terminal_packages();
		if ( ! isset( $packages[ $index ] ) ) {
			wp_send_json( array( 'points' => array() ) );
		}
		$chosen = $packages[ $index ];
		$points = array();
		foreach ( Terminals::fitting( $chosen['country'], $chosen['network'], $chosen['packages'] ) as $point ) {
			$points[] = array(
				'id'     => (string) $point['id'],
				'name'   => (string) $point['name'],
				'street' => isset( $point['street'] ) ? (string) $point['street'] : '',
				'city'   => isset( $point['city'] ) ? (string) $point['city'] : '',
			);
		}
		wp_send_json( array( 'points' => $points ) );
	}

	public static function register_block_script( $registry ) {
		$registry->register( new TerminalBlockIntegration() );
	}

	/**
	 * Takes the picks the block sent with the order, refuses an order that
	 * misses its terminal or phone, and writes the picks onto the order's
	 * shipping lines.
	 */
	public static function validate_block( $order, $request = null ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$extensions = $request instanceof \WP_REST_Request ? $request->get_param( 'extensions' ) : null;
		if ( isset( $extensions['logillo']['points'] ) && is_array( $extensions['logillo']['points'] ) ) {
			foreach ( $extensions['logillo']['points'] as $index => $point_id ) {
				self::pick( (int) $index, (string) $point_id );
			}
		}
		$errors = self::validation_errors( $order->get_billing_phone(), method_exists( $order, 'get_shipping_phone' ) ? $order->get_shipping_phone() : '' );
		if ( $errors ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'logillo_terminal', implode( ' ', $errors ), 400 );
		}
		// Shipping lines are written one per package, in the packages' order.
		$packages = self::terminal_packages();
		$index    = 0;
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( TerminalMethod::ID === $item->get_method_id() && isset( $packages[ $index ] ) ) {
				self::write_line( $item, $packages[ $index ] );
				$item->save();
			}
			++$index;
		}
	}
}
