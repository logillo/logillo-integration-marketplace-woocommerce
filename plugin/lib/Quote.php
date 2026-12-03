<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * A quote the customer chose at checkout, as a shop keeps it with the order
 * so booking takes it while it holds.
 */
final class Quote {
	/**
	 * The fields kept: quote_id, pricing_id, pickup_date, valid_until,
	 * pickup_mode, service_id, tier, sell_price (minor units), currency.
	 */
	public static function chosen( array $quote, $pricing_id, $pickup_date ) {
		return array(
			'quote_id'    => (string) $quote['id'],
			'pricing_id'  => (string) $pricing_id,
			'pickup_date' => (string) $pickup_date,
			'valid_until' => isset( $quote['validUntil'] ) ? (string) $quote['validUntil'] : '',
			'pickup_mode' => isset( $quote['pickupMode'] ) ? (string) $quote['pickupMode'] : '',
			'service_id'  => isset( $quote['carrierServiceId'] ) ? (string) $quote['carrierServiceId'] : '',
			'tier'        => RateBook::tier_of( $quote ),
			'sell_price'  => (int) $quote['sellPrice'],
			'currency'    => isset( $quote['currency'] ) ? (string) $quote['currency'] : '',
		);
	}

	/**
	 * Whether a chosen quote can still be booked: it has an id, its
	 * collection date is not before the earliest one ($earliest, Y-m-d), and
	 * it holds for ten more minutes at least.
	 */
	public static function still_bookable( array $chosen, $earliest, $now ) {
		return '' !== (string) $chosen['quote_id']
			&& '' !== (string) $chosen['pickup_date'] && $chosen['pickup_date'] >= $earliest
			&& '' !== (string) $chosen['valid_until'] && strtotime( $chosen['valid_until'] ) > $now + 600;
	}

	/** The service's name, else the carrier's; '' when the quote names neither. */
	public static function name( array $quote ) {
		foreach ( array( 'carrierServiceName', 'carrierName' ) as $field ) {
			$name = trim( (string) ( isset( $quote[ $field ] ) ? $quote[ $field ] : '' ) );
			if ( '' !== $name ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * When the carrier says the parcel arrives, for a plugin to word: the
	 * date (Y-m-d) it arrives by, else the transit time span and unit
	 * (business_days, calendar_days or hours); null when the quote says
	 * neither.
	 *
	 * @return array|null by, or min, max and unit.
	 */
	public static function estimate( array $quote ) {
		if ( ! empty( $quote['deliveryEstimateTo'] ) ) {
			$day = substr( (string) $quote['deliveryEstimateTo'], 0, 10 );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
				return array( 'by' => $day );
			}
		}
		$min  = isset( $quote['transitTimeMin'] ) ? (int) $quote['transitTimeMin'] : 0;
		$max  = isset( $quote['transitTimeMax'] ) ? (int) $quote['transitTimeMax'] : 0;
		$unit = isset( $quote['transitTimeUnit'] ) ? (string) $quote['transitTimeUnit'] : '';
		if ( $max <= 0 || ! in_array( $unit, array( 'business_days', 'calendar_days', 'hours' ), true ) ) {
			return null;
		}
		return array( 'min' => $min > 0 && $min < $max ? $min : $max, 'max' => $max, 'unit' => $unit );
	}
}
