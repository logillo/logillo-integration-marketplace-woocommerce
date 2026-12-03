<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * Which of Logillo's quotes a shop offers its customers, and at what price.
 */
final class RateBook {
	/**
	 * The quotes to offer, cheapest first: only quotes in the shop's currency
	 * with a price, then as $mode says — `cheapest` the one cheapest quote,
	 * `tiers` the cheapest of each speed tier (economy, standard, express),
	 * `all` every quote.
	 */
	public static function select( array $quotes, $mode, $currency ) {
		$offered = array();
		foreach ( $quotes as $quote ) {
			if ( ! is_array( $quote ) || empty( $quote['id'] ) || ! isset( $quote['sellPrice'] ) ) {
				continue;
			}
			if ( strtoupper( (string) ( isset( $quote['currency'] ) ? $quote['currency'] : '' ) ) !== strtoupper( (string) $currency ) ) {
				continue;
			}
			$offered[] = $quote;
		}
		usort(
			$offered,
			static function ( $a, $b ) {
				return (int) $a['sellPrice'] <=> (int) $b['sellPrice'];
			}
		);
		if ( 'all' === $mode || ! $offered ) {
			return $offered;
		}
		if ( 'cheapest' === $mode ) {
			return array( $offered[0] );
		}
		$by_tier = array();
		foreach ( $offered as $quote ) {
			$tier = self::tier_of( $quote );
			if ( ! isset( $by_tier[ $tier ] ) ) {
				$by_tier[ $tier ] = $quote;
			}
		}
		return array_values( $by_tier );
	}

	/** The quote's speed tier code; empty when its service has none. */
	public static function tier_of( array $quote ) {
		return isset( $quote['serviceTier']['code'] ) ? (string) $quote['serviceTier']['code'] : '';
	}

	/**
	 * What the customer pays, in major units: Logillo's price without VAT
	 * with the shop's markup, rounded up to $round_to when it is above zero.
	 */
	public static function shopper_cost( $sell_minor, $markup_percent, $markup_fixed, $round_to ) {
		$cost = (int) $sell_minor / 100;
		$cost = $cost * ( 1 + (float) $markup_percent / 100 ) + (float) $markup_fixed;
		$step = (float) $round_to;
		if ( $step > 0 ) {
			$cost = ceil( round( $cost / $step, 6 ) ) * $step;
		}
		return round( max( 0.0, $cost ), 2 );
	}

	/**
	 * The quote to book when the one chosen at checkout can no longer be:
	 * the same service, else the cheapest of the same tier, else the cheapest.
	 * Quotes in the shop's currency are preferred.
	 */
	public static function replacement( array $quotes, $service_id, $tier, $currency ) {
		$priced = self::select( $quotes, 'all', $currency );
		if ( ! $priced ) {
			$priced = array();
			foreach ( $quotes as $quote ) {
				if ( is_array( $quote ) && ! empty( $quote['id'] ) && isset( $quote['sellPrice'] ) ) {
					$priced[] = $quote;
				}
			}
			usort(
				$priced,
				static function ( $a, $b ) {
					return (int) $a['sellPrice'] <=> (int) $b['sellPrice'];
				}
			);
		}
		if ( ! $priced ) {
			return null;
		}
		if ( '' !== (string) $service_id ) {
			foreach ( $priced as $quote ) {
				if ( isset( $quote['carrierServiceId'] ) && $quote['carrierServiceId'] === $service_id ) {
					return $quote;
				}
			}
		}
		if ( '' !== (string) $tier ) {
			foreach ( $priced as $quote ) {
				if ( self::tier_of( $quote ) === $tier ) {
					return $quote;
				}
			}
		}
		return $priced[0];
	}
}
