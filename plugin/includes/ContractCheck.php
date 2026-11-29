<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * What a parcel terminal option keeps of the checks of the shop's contract,
 * per country: whether Logillo delivers to the network there, shown in the
 * option's settings. A check is made when the option is saved and by a
 * network sync (NetworkSync); a check that could not reach Logillo keeps the
 * last answer. Free of WordPress.
 *
 * A record: status (available, unavailable or pending), at (when Logillo
 * last answered), tried (the last try) and failed (the last try could not
 * reach Logillo).
 */
final class ContractCheck {
	/** Whether Logillo answered that it delivers. */
	public static function offered( $record ) {
		return is_array( $record ) && isset( $record['status'] ) && TerminalCheck::AVAILABLE === $record['status'];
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
