<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the shop's Logillo contract delivers to a parcel terminal network
 * in a country, as the last check found: a parcel terminal option is offered
 * at checkout only where it does. The check runs when the shop saves the
 * option, daily after an answer, and hourly while there is none or the last
 * try could not reach Logillo; a try that could not reach Logillo keeps the
 * last answer. Free of WordPress.
 *
 * A record: status (available, unavailable or pending), at (when Logillo
 * last answered), tried (the last try) and failed (the last try could not
 * reach Logillo).
 */
final class ContractCheck {
	const DAY  = 86400;
	const HOUR = 3600;

	/** Whether the option is offered in the country: only on an answer that Logillo delivers. */
	public static function offered( $record ) {
		return is_array( $record ) && isset( $record['status'] ) && TerminalCheck::AVAILABLE === $record['status'];
	}

	/** Whether the country is checked again now. */
	public static function due( $record, $now, $force = false ) {
		if ( $force || ! is_array( $record ) || empty( $record['tried'] ) ) {
			return true;
		}
		$answered = isset( $record['status'] ) && TerminalCheck::PENDING !== $record['status'] && empty( $record['failed'] );
		return (int) $now - (int) $record['tried'] >= ( $answered ? self::DAY : self::HOUR );
	}

	/**
	 * The record after a check: TerminalCheck::run's result, where `error`
	 * marks a try that could not reach Logillo. An answer replaces the
	 * record; a pending search or a failed try keeps the last answer.
	 */
	public static function after( $record, array $check, $now ) {
		$record    = is_array( $record ) ? $record : array();
		$no_answer = ! empty( $check['error'] ) || TerminalCheck::PENDING === $check['status'];
		if ( $no_answer ) {
			return array(
				'status' => isset( $record['status'] ) ? $record['status'] : TerminalCheck::PENDING,
				'at'     => isset( $record['at'] ) ? (int) $record['at'] : 0,
				'tried'  => (int) $now,
				'failed' => true,
			);
		}
		return array(
			'status' => $check['status'],
			'at'     => (int) $now,
			'tried'  => (int) $now,
			'failed' => false,
		);
	}

	/**
	 * The records by country from what an option saved: 0.2.0 kept one
	 * check, {status, country, at}, for the first country only.
	 */
	public static function records( $saved ) {
		if ( ! is_array( $saved ) ) {
			return array();
		}
		if ( isset( $saved['status'], $saved['country'] ) ) {
			$at = isset( $saved['at'] ) ? (int) $saved['at'] : 0;
			return array(
				strtoupper( (string) $saved['country'] ) => array(
					'status' => (string) $saved['status'],
					'at'     => $at,
					'tried'  => $at,
					'failed' => false,
				),
			);
		}
		return $saved;
	}
}
