<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a shipment's parcels fit a parcel terminal: no more packages than
 * it takes in one shipment, none heavier than its weight limit, and each
 * package within its compartment's sides. A limit the terminal does not
 * state is no limit. The same rule as Logillo's own (pickup point limits).
 */
final class PointLimits {
	/**
	 * @param array $point    A point from a published list, its limits as
	 *                        maxPackages, maxWeightKg, maxLengthCm,
	 *                        maxWidthCm, maxHeightCm.
	 * @param array $packages Package rows: quantity, weightKg, lengthCm,
	 *                        widthCm, heightCm.
	 */
	public static function fits( array $point, array $packages ) {
		$max_packages = self::limit( $point, 'maxPackages' );
		if ( null !== $max_packages ) {
			$count = 0;
			foreach ( $packages as $package ) {
				$count += (int) ( isset( $package['quantity'] ) ? $package['quantity'] : 0 );
			}
			if ( $count > $max_packages ) {
				return false;
			}
		}

		$max_weight = self::limit( $point, 'maxWeightKg' );
		$limits     = array( self::limit( $point, 'maxLengthCm' ), self::limit( $point, 'maxWidthCm' ), self::limit( $point, 'maxHeightCm' ) );
		// Three stated sides are a compartment whichever is named length.
		if ( null !== $limits[0] && null !== $limits[1] && null !== $limits[2] ) {
			rsort( $limits );
		}
		foreach ( $packages as $package ) {
			if ( null !== $max_weight && (float) ( isset( $package['weightKg'] ) ? $package['weightKg'] : 0 ) > $max_weight ) {
				return false;
			}
			$sides = array(
				(float) ( isset( $package['lengthCm'] ) ? $package['lengthCm'] : 0 ),
				(float) ( isset( $package['widthCm'] ) ? $package['widthCm'] : 0 ),
				(float) ( isset( $package['heightCm'] ) ? $package['heightCm'] : 0 ),
			);
			rsort( $sides );
			foreach ( $limits as $rank => $limit ) {
				if ( null !== $limit && $sides[ $rank ] > $limit ) {
					return false;
				}
			}
		}
		return true;
	}

	private static function limit( array $point, $key ) {
		return isset( $point[ $key ] ) && is_numeric( $point[ $key ] ) ? (float) $point[ $key ] : null;
	}
}
