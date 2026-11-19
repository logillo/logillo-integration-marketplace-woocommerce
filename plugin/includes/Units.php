<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's weight and dimension units into the kilograms and
 * centimetres Logillo prices in.
 */
final class Units {
	public static function to_kg( $value, $unit ) {
		$value = (float) $value;
		switch ( strtolower( (string) $unit ) ) {
			case 'g':
				return $value / 1000;
			case 'lbs':
			case 'lb':
				return $value * 0.45359237;
			case 'oz':
				return $value * 0.028349523125;
			default:
				return $value;
		}
	}

	public static function to_cm( $value, $unit ) {
		$value = (float) $value;
		switch ( strtolower( (string) $unit ) ) {
			case 'm':
				return $value * 100;
			case 'mm':
				return $value / 10;
			case 'in':
				return $value * 2.54;
			case 'yd':
				return $value * 91.44;
			default:
				return $value;
		}
	}
}
