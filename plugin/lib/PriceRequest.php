<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * The price inquiry a shop sends Logillo for an order or a cart: from the
 * shop's collection address and parcel rules (its settings), the delivery
 * address and the goods.
 *
 * Settings read: party_id, the pickup_* address and contact, default_weight,
 * packaging_weight, box_length, box_width, box_height, max_parcel_weight.
 */
final class PriceRequest {
	/**
	 * The inquiry; null without a connected company, without a country and
	 * postcode to deliver to, or when nothing ships. With $place_id it prices
	 * the delivery to that place of parcel terminals instead of the address.
	 *
	 * @param array $to    country, postcode, city, state, address_1, address_2, company.
	 * @param array $lines The goods: Parcels::pack's lines.
	 */
	public static function build( array $to, array $lines, array $settings, \DateTimeImmutable $collection, $place_id = '' ) {
		$get      = static function ( $key ) use ( $to ) {
			return isset( $to[ $key ] ) ? trim( (string) $to[ $key ] ) : '';
		};
		$country  = strtoupper( $get( 'country' ) );
		$postcode = $get( 'postcode' );
		$to_place = '' !== (string) $place_id;
		if ( '' === (string) $settings['party_id'] || ( ! $to_place && ( '' === $country || '' === $postcode ) ) ) {
			return null;
		}
		$packages = self::parcels( $lines, $settings );
		if ( ! $packages ) {
			return null;
		}
		$request = array(
			'partyId'             => (string) $settings['party_id'],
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
			'deliveryCity'        => $get( 'city' ),
			'deliveryRegion'      => $get( 'state' ),
			'deliveryStreetLine1' => $get( 'address_1' ),
			'deliveryStreetLine2' => $get( 'address_2' ),
			'deliveryCompanyName' => $get( 'company' ),
			// A shop's customers are people at home unless the order names a company.
			'deliveryResidential' => '' === $get( 'company' ),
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

	/**
	 * A price inquiry for one parcel of the shop's default box and weight to
	 * a place of parcel terminals: what a shop's contract check prices.
	 */
	public static function default_parcel( array $settings, \DateTimeImmutable $collection, $place_id ) {
		return self::build( array(), array( array( 'quantity' => 1 ) ), $settings, $collection, $place_id );
	}

	/** The parcels goods ship as, by the shop's parcel rules. */
	public static function parcels( array $lines, array $settings ) {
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
}
