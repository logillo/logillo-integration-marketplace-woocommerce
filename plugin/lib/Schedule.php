<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * When the shop hands its parcels over: the collection date a price inquiry
 * asks for, and the window a courier pickup is registered for. Working days
 * run Monday to Friday, in the shop's own time zone.
 */
final class Schedule {
	/**
	 * The collection date for an order placed at $now: today on a working day
	 * before the cut-off, else the next working day; then as many working days
	 * more as the shop needs to prepare an order.
	 */
	public static function collection_date( \DateTimeImmutable $now, $cutoff, $handling_days ) {
		$day = $now->setTime( 0, 0 );
		if ( ! self::is_working_day( $day ) || self::minutes_of( $now ) >= self::minutes( $cutoff ) ) {
			$day = self::next_working_day( $day );
		}
		for ( $i = 0; $i < max( 0, (int) $handling_days ); $i++ ) {
			$day = self::next_working_day( $day );
		}
		return $day;
	}

	/**
	 * The pickup window on a collection date, from and to as HH:MM in the
	 * date's time zone.
	 *
	 * @return \DateTimeImmutable[] Ready and close.
	 */
	public static function window( \DateTimeImmutable $date, $from, $to ) {
		$ready = self::minutes( $from );
		$close = max( $ready + 60, self::minutes( $to ) );
		$start = $date->setTime( 0, 0 );
		return array(
			$start->setTime( intdiv( $ready, 60 ), $ready % 60 ),
			$start->setTime( min( 23, intdiv( $close, 60 ) ), 23 < intdiv( $close, 60 ) ? 59 : $close % 60 ),
		);
	}

	private static function next_working_day( \DateTimeImmutable $day ) {
		do {
			$day = $day->modify( '+1 day' );
		} while ( ! self::is_working_day( $day ) );
		return $day;
	}

	private static function is_working_day( \DateTimeImmutable $day ) {
		return (int) $day->format( 'N' ) <= 5;
	}

	private static function minutes_of( \DateTimeImmutable $moment ) {
		return (int) $moment->format( 'G' ) * 60 + (int) $moment->format( 'i' );
	}

	/** Minutes after midnight of an HH:MM time; 0 when it reads as none. */
	private static function minutes( $time ) {
		if ( ! preg_match( '/^\s*(\d{1,2}):(\d{2})\s*$/', (string) $time, $m ) ) {
			return 0;
		}
		return min( 23, (int) $m[1] ) * 60 + min( 59, (int) $m[2] );
	}
}
