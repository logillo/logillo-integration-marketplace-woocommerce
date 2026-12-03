<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * An order's goods as the parcels Logillo prices: one line of identical
 * parcels (code PACK). The box is the shop's default box, grown to fit the
 * largest item; the goods are split evenly over as many parcels as the
 * parcel weight limit needs.
 */
final class Parcels {
	/**
	 * @param array $lines Each: quantity, and per unit weightKg, lengthCm,
	 *                     widthCm, heightCm (0 or absent when the product
	 *                     states none).
	 * @param array $rules default_weight (kg per unit without a weight),
	 *                     packaging_weight (kg per parcel), box ([L, W, H] cm),
	 *                     max_parcel_weight (kg, 0 = no limit).
	 * @return array The package lines for a price inquiry; empty when nothing
	 *               needs shipping.
	 */
	public static function pack( array $lines, array $rules ) {
		$goods = 0.0;
		$units = 0;
		$size  = self::sorted( isset( $rules['box'] ) ? $rules['box'] : array( 30, 20, 15 ) );
		foreach ( $lines as $line ) {
			$quantity = isset( $line['quantity'] ) ? (int) $line['quantity'] : 0;
			if ( $quantity <= 0 ) {
				continue;
			}
			$weight = isset( $line['weightKg'] ) ? (float) $line['weightKg'] : 0.0;
			if ( $weight <= 0 ) {
				$weight = (float) $rules['default_weight'];
			}
			$goods += $weight * $quantity;
			$units += $quantity;

			$item = self::sorted(
				array(
					isset( $line['lengthCm'] ) ? $line['lengthCm'] : 0,
					isset( $line['widthCm'] ) ? $line['widthCm'] : 0,
					isset( $line['heightCm'] ) ? $line['heightCm'] : 0,
				)
			);
			if ( $item[2] > 0 ) {
				for ( $axis = 0; $axis < 3; $axis++ ) {
					$size[ $axis ] = max( $size[ $axis ], $item[ $axis ] );
				}
			}
		}
		if ( 0 === $units ) {
			return array();
		}

		$packaging = max( 0.0, (float) $rules['packaging_weight'] );
		$limit     = isset( $rules['max_parcel_weight'] ) ? (float) $rules['max_parcel_weight'] : 0.0;
		$parcels   = 1;
		if ( $limit > $packaging ) {
			$parcels = max( 1, (int) ceil( $goods / ( $limit - $packaging ) ) );
		}
		$per_parcel = round( $goods / $parcels + $packaging, 3 );

		return array(
			array(
				'code'     => 'PACK',
				'lengthCm' => (int) ceil( $size[0] ),
				'widthCm'  => (int) ceil( $size[1] ),
				'heightCm' => (int) ceil( $size[2] ),
				'weightKg' => max( 0.01, $per_parcel ),
				'quantity' => $parcels,
			),
		);
	}

	/** Three sides, longest first, none below zero. */
	private static function sorted( array $sides ) {
		$sides = array_map(
			static function ( $side ) {
				return max( 0.0, (float) $side );
			},
			array_values( array_slice( array_pad( $sides, 3, 0 ), 0, 3 ) )
		);
		rsort( $sides );
		return $sides;
	}
}
