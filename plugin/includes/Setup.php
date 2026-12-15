<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\SettingsRules;

defined( 'ABSPATH' ) || exit;

/**
 * Where the shop stands in setting the plugin up, in the order a shop owner
 * goes: connected to Logillo, a complete collection address, shipping
 * options in its zones. Checkout offers Logillo and orders book only once
 * the first two are done (ready()); the settings page shows all three as a
 * checklist and opens each step after the one before.
 */
final class Setup {
	public static function connected( ?array $settings = null ) {
		$settings = $settings ?: Settings::get();
		return '' !== (string) $settings['party_id'] && '' !== trim( (string) $settings['api_key'] );
	}

	/** The required collection fields the shop has left blank (after its store address filled what it could). */
	public static function missing( ?array $settings = null ) {
		return SettingsRules::missing_collection( $settings ?: Settings::get() );
	}

	/** Whether Logillo can price and book for the shop: connected, with a complete collection address. */
	public static function ready() {
		$settings = Settings::get();
		return self::connected( $settings ) && ! self::missing( $settings );
	}

	/** The Logillo options in the shop's zones: how many there are and how many are enabled. */
	public static function options() {
		$added = 0;
		$on    = 0;
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array( 'added' => 0, 'on' => 0 );
		}
		$zones   = \WC_Shipping_Zones::get_zones();
		$zones[] = array( 'shipping_methods' => ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods() );
		foreach ( $zones as $zone ) {
			foreach ( $zone['shipping_methods'] as $method ) {
				if ( in_array( $method->id, array( Plugin::METHOD_ID, TerminalMethod::ID ), true ) ) {
					$added++;
					$on += 'yes' === $method->enabled ? 1 : 0;
				}
			}
		}
		return array( 'added' => $added, 'on' => $on );
	}

	/** What the shop must still do before booking, in its own words; empty when ready. */
	public static function todo() {
		if ( ! self::connected() ) {
			return array( __( 'Connect your Logillo API key.', 'logillo-shipping' ) );
		}
		$missing = self::missing();
		if ( ! $missing ) {
			return array();
		}
		$labels = self::labels();
		return array(
			/* translators: %s: the settings left blank, such as Contact phone, Postcode */
			sprintf( __( 'Fill in the collection address: %s.', 'logillo-shipping' ), implode( ', ', array_map( static function ( $field ) use ( $labels ) {
				return $labels[ $field ];
			}, $missing ) ) ),
		);
	}

	/** Every setting's name as the settings page shows it. */
	public static function labels() {
		return array(
			'api_key'                => __( 'API key', 'logillo-shipping' ),
			'region'                 => __( 'Region', 'logillo-shipping' ),
			'pickup_company'         => __( 'Company', 'logillo-shipping' ),
			'pickup_contact_name'    => __( 'Contact person', 'logillo-shipping' ),
			'pickup_phone'           => __( 'Contact phone', 'logillo-shipping' ),
			'pickup_email'           => __( 'Contact email', 'logillo-shipping' ),
			'pickup_street1'         => __( 'Street', 'logillo-shipping' ),
			'pickup_street2'         => __( 'Street, second line', 'logillo-shipping' ),
			'pickup_city'            => __( 'City', 'logillo-shipping' ),
			'pickup_postcode'        => __( 'Postcode', 'logillo-shipping' ),
			'pickup_country'         => __( 'Country', 'logillo-shipping' ),
			'handling_days'          => __( 'Days to prepare an order', 'logillo-shipping' ),
			'cutoff_time'            => __( 'Same-day cut-off', 'logillo-shipping' ),
			'pickup_from'            => __( 'Parcels ready from', 'logillo-shipping' ),
			'pickup_to'              => __( 'Collect by', 'logillo-shipping' ),
			'terminal_default_price' => __( 'Default parcel terminal price', 'logillo-shipping' ),
			'box_length'             => __( 'Box length, cm', 'logillo-shipping' ),
			'box_width'              => __( 'Box width, cm', 'logillo-shipping' ),
			'box_height'             => __( 'Box height, cm', 'logillo-shipping' ),
			'packaging_weight'       => __( 'Packaging weight per box, kg', 'logillo-shipping' ),
			'default_weight'         => __( 'Weight of a product without one, kg', 'logillo-shipping' ),
			'max_parcel_weight'      => __( 'Heaviest box, kg', 'logillo-shipping' ),
			'quote_timeout'          => __( 'Wait for prices, seconds', 'logillo-shipping' ),
		);
	}
}
