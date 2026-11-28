<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Prices a cart or an order with Logillo. A price search runs once per cart
 * and address: its final result is kept for half an hour, and a search still
 * running when checkout stopped waiting is rejoined by its id rather than
 * priced again.
 */
final class Quoter {
	const RESULT_TTL     = 1800;
	const PENDING_TTL    = 600;
	const SESSION_KEY    = 'logillo_pending';
	const FINAL_STATUSES = array( 'completed', 'completed_with_errors', 'failed', 'invalid' );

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
		$nowhere = array( 'country' => '', 'postcode' => '', 'city' => '', 'state' => '', 'address_1' => '', 'address_2' => '', 'company' => '' );
		return self::request( $nowhere, array( array( 'quantity' => 1 ) ), $settings, self::collection_date( $settings ), $place_id );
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
		return Parcels::pack(
			$lines,
			array(
				'default_weight'    => (float) $settings['default_weight'],
				'packaging_weight'  => (float) $settings['packaging_weight'],
				'box'               => array( (float) $settings['box_length'], (float) $settings['box_width'], (float) $settings['box_height'] ),
				'max_parcel_weight' => (float) $settings['max_parcel_weight'],
			)
		);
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
		$signature = md5( (string) wp_json_encode( $request ) );
		$final_key = 'logillo_q_' . $signature;
		$wait_key  = 'logillo_p_' . $signature;
		if ( $use_cache ) {
			$final = get_transient( $final_key );
			if ( is_array( $final ) ) {
				return $final;
			}
		}

		$api        = Plugin::api();
		$pricing_id = $use_cache ? (string) get_transient( $wait_key ) : '';
		try {
			if ( '' === $pricing_id ) {
				$pricing_id = $api->create_pricing( $request );
				if ( $use_cache ) {
					set_transient( $wait_key, $pricing_id, self::PENDING_TTL );
				}
			}
			$result = $api->price( $pricing_id, $timeout );
		} catch ( ApiError $e ) {
			if ( $e->timed_out ) {
				Plugin::log( sprintf( 'Price search %s still running after %ds; rejoined on the next calculation.', $pricing_id, $timeout ) );
				self::mark_pending( true );
				return null;
			}
			delete_transient( $wait_key );
			throw $e;
		}

		$result               = is_array( $result ) ? $result : array();
		$result['pricingId']  = $pricing_id;
		$result['pickupDate'] = $request['pickupDate'];
		$result['quotes']     = isset( $result['quotes'] ) && is_array( $result['quotes'] ) ? $result['quotes'] : array();
		if ( in_array( isset( $result['status'] ) ? $result['status'] : '', self::FINAL_STATUSES, true ) ) {
			if ( $use_cache ) {
				set_transient( $final_key, $result, self::RESULT_TTL );
				delete_transient( $wait_key );
			}
			self::mark_pending( false );
		} else {
			self::mark_pending( true );
		}
		return $result;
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
		$country  = strtoupper( trim( (string) $to['country'] ) );
		$postcode = trim( (string) $to['postcode'] );
		$to_place = '' !== (string) $place_id;
		if ( '' === $settings['party_id'] || ( ! $to_place && ( '' === $country || '' === $postcode ) ) ) {
			return null;
		}
		$packages = self::pack( $lines, $settings );
		if ( ! $packages ) {
			return null;
		}
		$request = array(
			'partyId'             => $settings['party_id'],
			'pickupDate'          => $collection->format( 'Y-m-d' ),
			'pickupCountryCode'   => $settings['pickup_country'],
			'pickupPostalCode'    => $settings['pickup_postcode'],
			'pickupCity'          => $settings['pickup_city'],
			'pickupStreetLine1'   => $settings['pickup_street1'],
			'pickupStreetLine2'   => $settings['pickup_street2'],
			'pickupCompanyName'   => $settings['pickup_company'],
			'pickupContactName'   => $settings['pickup_contact_name'],
			'pickupContactPhone'  => $settings['pickup_phone'],
			'pickupContactEmail'  => $settings['pickup_email'],
			'deliveryCountryCode' => $country,
			'deliveryPostalCode'  => $postcode,
			'deliveryCity'        => trim( (string) $to['city'] ),
			'deliveryRegion'      => trim( (string) $to['state'] ),
			'deliveryStreetLine1' => trim( (string) $to['address_1'] ),
			'deliveryStreetLine2' => trim( (string) $to['address_2'] ),
			'deliveryCompanyName' => trim( (string) $to['company'] ),
			// A shop's customers are people at home unless the order names a company.
			'deliveryResidential' => '' === trim( (string) $to['company'] ),
			'packages'            => $packages,
		);
		if ( $to_place ) {
			// The place's own address is the delivery stop, and a terminal is
			// no household.
			foreach ( array( 'deliveryCountryCode', 'deliveryPostalCode', 'deliveryCity', 'deliveryRegion', 'deliveryStreetLine1', 'deliveryStreetLine2', 'deliveryCompanyName' ) as $field ) {
				unset( $request[ $field ] );
			}
			$request['deliveryPickupPointPlaceId'] = (string) $place_id;
			$request['deliveryResidential']        = false;
		}
		return array_filter(
			$request,
			static function ( $value ) {
				return ! ( is_string( $value ) && '' === trim( $value ) );
			}
		);
	}
}
