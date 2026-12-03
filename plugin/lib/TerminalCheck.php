<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * Whether Logillo delivers to a parcel terminal: a price search to the
 * terminal's place, and the cheapest quote for that very terminal. Run when a
 * customer picks a terminal, so a terminal Logillo cannot reach is turned
 * down before the order is paid, and when a shop checks its contract.
 */
final class TerminalCheck {
	const AVAILABLE   = 'available';
	const UNAVAILABLE = 'unavailable';
	const PENDING     = 'pending';

	/**
	 * Checks a terminal for a price search $request already made to its
	 * place. Returns the status and, when available, the quote with the
	 * search's id and collection date. Without $use_cache the search is its
	 * own: a contract check always asks Logillo. `error` marks a try that
	 * could not reach Logillo.
	 */
	public static function run( PriceSearch $search, array $request, $point_id, $currency, $timeout, $use_cache = true ) {
		try {
			$result = $search->run( $request, $timeout, $use_cache );
		} catch ( ApiError $e ) {
			$search->log( sprintf( 'Checking parcel terminal %s failed: %s', $point_id, $e->describe() ), 'error' );
			return array( 'status' => self::UNAVAILABLE, 'error' => true );
		}
		if ( ! $result ) {
			return array( 'status' => self::PENDING );
		}
		$quote = RateBook::replacement( self::quotes_for( $result['quotes'], $point_id ), '', '', $currency );
		if ( ! $quote ) {
			$running = isset( $result['status'] ) && ! PriceSearch::is_final( $result );
			return array( 'status' => $running ? self::PENDING : self::UNAVAILABLE );
		}
		return array(
			'status'     => self::AVAILABLE,
			'quote'      => $quote,
			'pricingId'  => $result['pricingId'],
			'pickupDate' => $result['pickupDate'],
		);
	}

	/** The quotes that deliver to the terminal itself. */
	public static function quotes_for( array $quotes, $point_id ) {
		return array_values(
			array_filter(
				$quotes,
				static function ( $quote ) use ( $point_id ) {
					return isset( $quote['deliveryPickupPoint']['id'] ) && (string) $quote['deliveryPickupPoint']['id'] === (string) $point_id;
				}
			)
		);
	}

	/**
	 * A contract check's finding for a network sync: SyncPlan::AVAILABLE,
	 * UNAVAILABLE, or NO_ANSWER when Logillo could not be reached or did not
	 * answer in time.
	 */
	public static function finding( array $check ) {
		if ( ! empty( $check['error'] ) || self::PENDING === $check['status'] ) {
			return SyncPlan::NO_ANSWER;
		}
		return self::AVAILABLE === $check['status'] ? SyncPlan::AVAILABLE : SyncPlan::UNAVAILABLE;
	}

	/**
	 * What booking needs of a checked quote, so it takes the quote while it
	 * holds: quote_id, pricing_id, pickup_date, valid_until, pickup_mode,
	 * service_id, tier, sell_price, currency. Empty unless available.
	 */
	public static function chosen( array $check ) {
		if ( self::AVAILABLE !== $check['status'] ) {
			return array();
		}
		return Quote::chosen( $check['quote'], $check['pricingId'], $check['pickupDate'] );
	}
}
