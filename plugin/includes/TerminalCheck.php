<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Whether Logillo delivers to a parcel terminal: a price search to the
 * terminal's place, and the cheapest quote for that very terminal. Run when a
 * customer picks a terminal, so a terminal Logillo cannot reach is turned
 * down before the order is paid, and when a shop saves a parcel terminal
 * method, as a check of its contract.
 */
final class TerminalCheck {
	const AVAILABLE   = 'available';
	const UNAVAILABLE = 'unavailable';
	const PENDING     = 'pending';

	/**
	 * Checks a terminal for a price search $request already made to its
	 * place. Returns the status and, when available, the quote with the
	 * search's id and collection date. Without $use_cache the search is its
	 * own: a contract check always asks Logillo.
	 */
	public static function run( array $request, $point_id, $currency, $timeout, $use_cache = true ) {
		try {
			$result = Quoter::price( $request, $timeout, $use_cache );
		} catch ( ApiError $e ) {
			Plugin::log( sprintf( 'Checking parcel terminal %s failed: %s', $point_id, $e->describe() ), 'error' );
			// Refused at checkout; `error` keeps a contract check's last answer.
			return array( 'status' => self::UNAVAILABLE, 'error' => true );
		}
		if ( ! $result ) {
			return array( 'status' => self::PENDING );
		}
		$quote = RateBook::replacement( self::quotes_for( $result['quotes'], $point_id ), '', '', $currency );
		if ( ! $quote ) {
			$running = isset( $result['status'] ) && ! in_array( $result['status'], Quoter::FINAL_STATUSES, true );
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
	 * The order meta a checked quote leaves on the order's shipping line, so
	 * booking takes it while it holds.
	 */
	public static function line_meta( array $check ) {
		if ( self::AVAILABLE !== $check['status'] ) {
			return array();
		}
		$quote = $check['quote'];
		return array(
			'_logillo_quote_id'    => (string) $quote['id'],
			'_logillo_pricing_id'  => (string) $check['pricingId'],
			'_logillo_pickup_date' => (string) $check['pickupDate'],
			'_logillo_valid_until' => isset( $quote['validUntil'] ) ? (string) $quote['validUntil'] : '',
			'_logillo_pickup_mode' => isset( $quote['pickupMode'] ) ? (string) $quote['pickupMode'] : '',
			'_logillo_service_id'  => isset( $quote['carrierServiceId'] ) ? (string) $quote['carrierServiceId'] : '',
			'_logillo_tier'        => RateBook::tier_of( $quote ),
			'_logillo_sell_price'  => (int) $quote['sellPrice'],
			'_logillo_currency'    => isset( $quote['currency'] ) ? (string) $quote['currency'] : '',
		);
	}
}
