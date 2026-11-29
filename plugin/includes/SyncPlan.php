<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The plan of a network sync (NetworkSync): one task per shipping zone and
 * parcel terminal network with terminals in the zone's countries, and how a
 * task ends. Free of WordPress.
 *
 * A task: zone_id, zone (its name), key and network (the network's key and
 * name), countries (the zone's countries the network has terminals in), next
 * (the country checked next), seen (country => what its check found), outcome
 * and instance_id (the option created). Outcomes: exists (the zone has an
 * option for the network already), deliver (the contract delivers: an option
 * is to be created), created, unavailable (the contract delivers in none of
 * the countries) and no_answer (Logillo did not answer for some country, and
 * none delivers).
 */
final class SyncPlan {
	const AVAILABLE   = 'available';
	const UNAVAILABLE = 'unavailable';
	const NO_ANSWER   = 'no_answer';

	/**
	 * The tasks. $zones: each { id, name, countries, keys (the networks the
	 * zone has an option for) }; $networks: country => { key => name }.
	 */
	public static function tasks( array $zones, array $networks ) {
		$tasks = array();
		foreach ( $zones as $zone ) {
			$by_key = array();
			foreach ( $zone['countries'] as $country ) {
				foreach ( isset( $networks[ $country ] ) ? $networks[ $country ] : array() as $key => $name ) {
					if ( ! isset( $by_key[ $key ] ) ) {
						$by_key[ $key ] = array( 'name' => $name, 'countries' => array() );
					}
					$by_key[ $key ]['countries'][] = $country;
				}
			}
			foreach ( $by_key as $key => $network ) {
				$exists  = in_array( (string) $key, array_map( 'strval', $zone['keys'] ), true );
				$tasks[] = array(
					'zone_id'     => (int) $zone['id'],
					'zone'        => (string) $zone['name'],
					'key'         => (string) $key,
					'network'     => (string) $network['name'],
					'countries'   => $network['countries'],
					'next'        => 0,
					'seen'        => array(),
					'outcome'     => $exists ? 'exists' : null,
					'instance_id' => 0,
				);
			}
		}
		return $tasks;
	}

	/** The first task still to check, by its index; null when every task has ended. */
	public static function next( array $tasks ) {
		foreach ( $tasks as $index => $task ) {
			if ( null === $task['outcome'] ) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * The task after its next country's check found $found (AVAILABLE,
	 * UNAVAILABLE or NO_ANSWER). The first country the contract delivers in
	 * ends it as deliver; checking every country without one ends it.
	 */
	public static function advance( array $task, $found ) {
		$country                  = $task['countries'][ $task['next'] ];
		$task['seen'][ $country ] = $found;
		$task['next']++;
		if ( self::AVAILABLE === $found ) {
			$task['outcome'] = 'deliver';
		} elseif ( $task['next'] >= count( $task['countries'] ) ) {
			$task['outcome'] = in_array( self::NO_ANSWER, $task['seen'], true ) ? self::NO_ANSWER : self::UNAVAILABLE;
		}
		return $task;
	}

	/** How far the sync is: tasks ended, of all. */
	public static function progress( array $tasks ) {
		$ended = 0;
		foreach ( $tasks as $task ) {
			if ( null !== $task['outcome'] && 'deliver' !== $task['outcome'] ) {
				$ended++;
			}
		}
		return array( $ended, count( $tasks ) );
	}
}
