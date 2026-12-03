<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;
use Logillo\Marketplace\PriceRequest;
use Logillo\Marketplace\PriceSearch;
use Logillo\Marketplace\Quote;
use Logillo\Marketplace\Schedule;
use Logillo\Marketplace\Units;

defined( 'ABSPATH' ) || exit;

/**
 * Prices a cart or an order with Logillo: WooCommerce's carts and orders as
 * the library's price inquiries (PriceRequest), run by its PriceSearch.
 */
final class Quoter {
	const SESSION_KEY = 'logillo_pending';

	/**
	 * The price inquiry for a cart's shipping package; null until the
	 * customer has given a country and postcode, or when nothing ships.
	 * With $place_id it prices the delivery to that place of parcel
	 * terminals instead of the address.
	 */
	public static function request_for_package( array $package, array $settings, $place_id = '' ) {
		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		return self::request(
			array(
				'country'   => isset( $destination['country'] ) ? $destination['country'] : '',
				'postcode'  => isset( $destination['postcode'] ) ? $destination['postcode'] : '',
				'city'      => isset( $destination['city'] ) ? $destination['city'] : '',
				'state'     => isset( $destination['state'] ) ? $destination['state'] : '',
				'address_1' => isset( $destination['address_1'] ) ? $destination['address_1'] : ( isset( $destination['address'] ) ? $destination['address'] : '' ),
				'address_2' => isset( $destination['address_2'] ) ? $destination['address_2'] : '',
				'company'   => '',
			),
			self::package_lines( $package ),
			$settings,
			self::collection_date( $settings ),
			$place_id
		);
	}

	/**
	 * The price inquiry for an order, collected on the next collection date;
	 * to the place of parcel terminals $place_id when given.
	 */
	public static function request_for_order( \WC_Order $order, array $settings, $place_id = '' ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( $product instanceof \WC_Product && $product->needs_shipping() ) {
				$lines[] = self::line( $product, (int) $item->get_quantity() );
			}
		}
		$shipping = $order->has_shipping_address();
		return self::request(
			array(
				'country'   => $shipping ? $order->get_shipping_country() : $order->get_billing_country(),
				'postcode'  => $shipping ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
				'city'      => $shipping ? $order->get_shipping_city() : $order->get_billing_city(),
				'state'     => $shipping ? $order->get_shipping_state() : $order->get_billing_state(),
				'address_1' => $shipping ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
				'address_2' => $shipping ? $order->get_shipping_address_2() : $order->get_billing_address_2(),
				'company'   => $shipping ? $order->get_shipping_company() : $order->get_billing_company(),
			),
			$lines,
			$settings,
			self::collection_date( $settings ),
			$place_id
		);
	}

	/**
	 * A price inquiry for one parcel of the shop's default box and weight to
	 * a place of parcel terminals: what a shop's contract check prices.
	 */
	public static function request_for_default_parcel( array $settings, $place_id ) {
		return PriceRequest::default_parcel( $settings, self::collection_date( $settings ), $place_id );
	}

	/** The parcels a cart's shipping package ships as. */
	public static function packages_for_package( array $package, array $settings ) {
		return self::pack( self::package_lines( $package ), $settings );
	}

	private static function package_lines( array $package ) {
		$lines = array();
		foreach ( isset( $package['contents'] ) ? (array) $package['contents'] : array() as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			if ( $product instanceof \WC_Product && $product->needs_shipping() ) {
				$lines[] = self::line( $product, isset( $item['quantity'] ) ? (int) $item['quantity'] : 0 );
			}
		}
		return $lines;
	}

	private static function pack( array $lines, array $settings ) {
		return PriceRequest::parcels( $lines, $settings );
	}

	/** The first collection date from now, in the shop's time zone. */
	public static function collection_date( array $settings ) {
		return Schedule::collection_date( current_datetime(), $settings['cutoff_time'], (int) $settings['handling_days'] );
	}

	/**
	 * Prices an inquiry. Returns the quote result with `pricingId` and
	 * `pickupDate` added, partial while `status` is `running`; null when no
	 * answer came in $timeout seconds — the search goes on, and the next call
	 * for the same inquiry picks it up. Without $use_cache the search is the
	 * caller's own: a booking's quote never reaches another checkout.
	 *
	 * @throws ApiError When Logillo refuses the inquiry.
	 */
	public static function price( array $request, $timeout, $use_cache = true ) {
		$search = self::search();
		$result = $search->run( $request, $timeout, $use_cache );
		self::mark_pending( $search->pending() );
		return $result;
	}

	/** The library's price search, with the shop's key and WordPress's transients. */
	public static function search() {
		return new PriceSearch( Plugin::api(), new WpStore(), array( Plugin::class, 'log' ) );
	}

	/**
	 * The order meta a quote chosen at checkout leaves on the order's
	 * shipping line, so booking takes it while it holds.
	 */
	public static function line_meta( array $quote, $pricing_id, $pickup_date ) {
		$meta = array();
		foreach ( Quote::chosen( $quote, $pricing_id, $pickup_date ) as $key => $value ) {
			$meta[ '_logillo_' . $key ] = $value;
		}
		return $meta;
	}

	/**
	 * While a price search is still running, each cart package carries a
	 * marker that changes every few seconds, so WooCommerce prices the cart
	 * again on its next update instead of reusing the rates it stored.
	 */
	public static function mark_pending_packages( $packages ) {
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->get( self::SESSION_KEY ) ) {
			foreach ( $packages as $index => $package ) {
				$packages[ $index ]['logillo_pending'] = (int) floor( time() / 5 );
			}
		}
		return $packages;
	}

	private static function mark_pending( $pending ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, $pending ? time() : null );
		}
	}

	private static function line( \WC_Product $product, $quantity ) {
		$weight_unit    = get_option( 'woocommerce_weight_unit', 'kg' );
		$dimension_unit = get_option( 'woocommerce_dimension_unit', 'cm' );
		return array(
			'quantity' => $quantity,
			'weightKg' => Units::to_kg( (float) $product->get_weight(), $weight_unit ),
			'lengthCm' => Units::to_cm( (float) $product->get_length(), $dimension_unit ),
			'widthCm'  => Units::to_cm( (float) $product->get_width(), $dimension_unit ),
			'heightCm' => Units::to_cm( (float) $product->get_height(), $dimension_unit ),
		);
	}

	private static function request( array $to, array $lines, array $settings, \DateTimeImmutable $collection, $place_id = '' ) {
		return PriceRequest::build( $to, $lines, $settings, $collection, $place_id );
	}
}
