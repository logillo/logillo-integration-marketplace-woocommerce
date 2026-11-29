<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's own settings: the shipping method's global settings, with the
 * store's address as the collection address until the shop states another.
 */
final class Settings {
	const OPTION = 'woocommerce_logillo_settings';

	public static function defaults() {
		$country = (string) get_option( 'woocommerce_default_country', '' );
		return array(
			'api_key'              => '',
			'region'               => Regions::DEFAULT_REGION,
			'party_id'             => '',
			'party_name'           => '',
			'terminal_default_price' => '0',
			'pickup_company'       => (string) get_bloginfo( 'name' ),
			'pickup_contact_name'  => '',
			'pickup_phone'         => '',
			'pickup_email'         => '',
			'pickup_street1'       => (string) get_option( 'woocommerce_store_address', '' ),
			'pickup_street2'       => (string) get_option( 'woocommerce_store_address_2', '' ),
			'pickup_city'          => (string) get_option( 'woocommerce_store_city', '' ),
			'pickup_postcode'      => (string) get_option( 'woocommerce_store_postcode', '' ),
			'pickup_country'       => strtoupper( (string) strtok( $country, ':' ) ),
			'handling_days'        => '0',
			'cutoff_time'          => '14:00',
			'pickup_from'          => '09:00',
			'pickup_to'            => '17:00',
			'register_pickup'      => 'yes',
			'default_weight'       => '0.5',
			'packaging_weight'     => '0.2',
			'box_length'           => '30',
			'box_width'            => '20',
			'box_height'           => '15',
			'max_parcel_weight'    => '25',
			'quote_timeout'        => '20',
			'complete_on_delivery' => 'no',
			'debug'                => 'no',
		);
	}

	/**
	 * The saved settings over the defaults. A blank address field takes the
	 * store's own, so a shop that never opened the settings still prices.
	 */
	public static function get() {
		$saved    = get_option( self::OPTION, array() );
		$defaults = self::defaults();
		$settings = array_merge( $defaults, is_array( $saved ) ? $saved : array() );
		foreach ( array( 'pickup_street1', 'pickup_city', 'pickup_postcode', 'pickup_country', 'pickup_company' ) as $key ) {
			if ( '' === trim( (string) $settings[ $key ] ) ) {
				$settings[ $key ] = $defaults[ $key ];
			}
		}
		$settings['pickup_country'] = strtoupper( trim( (string) $settings['pickup_country'] ) );
		// The addresses come with the region, never from a setting.
		$settings['region']     = Regions::key( $settings['region'] );
		$settings['api_base']   = Regions::api_base( $settings['region'] );
		$settings['lists_base'] = Regions::lists_base( $settings['region'] );
		return $settings;
	}

	public static function update( array $changes ) {
		$saved = get_option( self::OPTION, array() );
		update_option( self::OPTION, array_merge( is_array( $saved ) ? $saved : array(), $changes ) );
	}
}
