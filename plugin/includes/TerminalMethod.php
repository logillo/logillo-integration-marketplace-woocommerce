<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Delivery to a parcel terminal of one network, at the price the shop fixes.
 * A shop adds one per network it offers. At checkout the customer picks one
 * of the network's terminals in their country (TerminalCheckout), and booking
 * delivers to that terminal.
 */
class TerminalMethod extends \WC_Shipping_Method {
	const ID = 'logillo_terminal';

	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Logillo parcel terminal', 'logillo-shipping' );
		$this->method_description = __( "Delivery to a parcel terminal of one network, at a price you fix. The customer picks the terminal at checkout. Add one for each network you offer; the connection and collection address are under Logillo courier's settings.", 'logillo-shipping' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->init();
	}

	public function init() {
		$this->init_instance_form_fields();
		$this->title      = $this->get_option( 'title', __( 'Parcel terminal', 'logillo-shipping' ) );
		$this->tax_status = $this->get_option( 'tax_status', 'taxable' );
	}

	public function init_instance_form_fields() {
		$saved = $this->instance_id ? get_option( $this->get_instance_option_key(), array() ) : array();
		$saved = is_array( $saved ) ? $saved : array();

		$networks = array( '' => __( 'Choose a network', 'logillo-shipping' ) );
		$zone     = $this->zone_countries();
		foreach ( Terminals::all_networks() as $key => $network ) {
			$counts = array();
			foreach ( $network['countries'] as $country => $points ) {
				if ( ! $zone || in_array( $country, $zone, true ) ) {
					$counts[] = $country . ' ' . $points;
				}
			}
			if ( $counts ) {
				$networks[ $key ] = sprintf( '%s (%s)', $network['name'], implode( ', ', $counts ) );
			}
		}
		$chosen = isset( $saved['network'] ) ? (string) $saved['network'] : '';
		if ( '' !== $chosen && ! isset( $networks[ $chosen ] ) ) {
			/* translators: %s: the network the method was set to */
			$networks[ $chosen ] = sprintf( __( '%s — no longer listed', 'logillo-shipping' ), $chosen );
		}

		$this->instance_form_fields = array(
			'title'      => array(
				'title'       => __( 'Name', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( 'What your customers see, such as "Smartpost parcel terminal".', 'logillo-shipping' ),
				'default'     => __( 'Parcel terminal', 'logillo-shipping' ),
			),
			'network'    => array(
				'title'       => __( 'Network', 'logillo-shipping' ),
				'type'        => 'select',
				'default'     => '',
				'options'     => $networks,
				'description' => $this->check_description( $saved ),
			),
			'cost'       => array(
				'title'   => __( 'Price', 'logillo-shipping' ),
				'type'    => 'price',
				'default' => '',
			),
			'free_from'  => array(
				'title'       => __( 'Free from', 'logillo-shipping' ),
				'type'        => 'price',
				'description' => __( 'Cart subtotal from which this delivery is free. Blank: never.', 'logillo-shipping' ),
				'default'     => '',
			),
			'tax_status' => array(
				'title'   => __( 'Tax status', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => 'taxable',
				'options' => array(
					'taxable' => __( 'Taxable', 'logillo-shipping' ),
					'none'    => _x( 'None', 'Tax status', 'logillo-shipping' ),
				),
			),
		);
	}

	/** Saves the settings, then checks that Logillo delivers to the network for the shop. */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$this->instance_settings['contract'] = $this->check_contract();
		update_option( $this->get_instance_option_key(), $this->instance_settings, 'yes' );
		return $saved;
	}

	public function calculate_shipping( $package = array() ) {
		$settings = Settings::get();
		$key      = (string) $this->get_option( 'network', '' );
		$cost     = trim( (string) $this->get_option( 'cost', '' ) );
		$country  = isset( $package['destination']['country'] ) ? strtoupper( (string) $package['destination']['country'] ) : '';
		if ( '' === $settings['party_id'] || '' === $key || '' === $cost || '' === $country ) {
			return;
		}
		// Offered only where the network has a terminal that takes the parcels.
		if ( ! Terminals::fitting( $country, $key, Quoter::packages_for_package( $package, $settings ) ) ) {
			return;
		}
		$free_from = (string) $this->get_option( 'free_from', '' );
		$subtotal  = isset( $package['cart_subtotal'] ) ? (float) $package['cart_subtotal'] : 0.0;
		$free      = '' !== trim( $free_from ) && $subtotal >= (float) wc_format_decimal( $free_from );
		$this->add_rate(
			array(
				'id'        => $this->get_rate_id(),
				'label'     => $this->title,
				'cost'      => $free ? 0 : (float) wc_format_decimal( $cost ),
				'package'   => $package,
				'meta_data' => array(
					'_logillo_network' => $key,
					'_logillo_country' => $country,
				),
			)
		);
	}

	/**
	 * Prices one parcel of the shop's default box to a terminal of the
	 * network: available when Logillo has a service delivering there for the
	 * shop's company.
	 */
	private function check_contract() {
		$settings = Settings::get();
		$key      = (string) $this->get_option( 'network', '' );
		if ( '' === $key || '' === $settings['party_id'] ) {
			return array();
		}
		$countries = $this->zone_countries();
		if ( ! $countries ) {
			$network   = Terminals::all_networks();
			$countries = isset( $network[ $key ] ) ? array_keys( $network[ $key ]['countries'] ) : array();
		}
		foreach ( $countries as $country ) {
			$points = Terminals::points( $country, $key );
			if ( ! $points ) {
				continue;
			}
			$point   = $points[0];
			$request = Quoter::request_for_default_parcel( $settings, (string) $point['placeId'] );
			if ( ! $request ) {
				return array();
			}
			$check = TerminalCheck::run( $request, (string) $point['id'], get_woocommerce_currency(), max( 3, (int) $settings['quote_timeout'] ) );
			return array(
				'status'  => $check['status'],
				'country' => $country,
				'at'      => time(),
			);
		}
		return array();
	}

	private function check_description( array $saved ) {
		$check = isset( $saved['contract'] ) && is_array( $saved['contract'] ) ? $saved['contract'] : array();
		if ( empty( $check['status'] ) ) {
			return __( 'Saving checks that your Logillo contract delivers to this network.', 'logillo-shipping' );
		}
		if ( TerminalCheck::AVAILABLE === $check['status'] ) {
			/* translators: %s: a country code */
			return sprintf( __( 'Available on your Logillo contract (checked in %s).', 'logillo-shipping' ), $check['country'] );
		}
		if ( TerminalCheck::PENDING === $check['status'] ) {
			return __( 'Logillo did not answer in time; save again to check.', 'logillo-shipping' );
		}
		/* translators: %s: a country code */
		return sprintf( __( 'Your Logillo contract has no service delivering to this network (checked in %s). Ask Logillo before offering it.', 'logillo-shipping' ), $check['country'] );
	}

	/** The countries the method's zone covers; none for a zone of the rest of the world. */
	private function zone_countries() {
		if ( ! $this->instance_id || ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array();
		}
		$zone = \WC_Shipping_Zones::get_zone_by( 'instance_id', $this->instance_id );
		if ( ! $zone ) {
			return array();
		}
		$countries = array();
		foreach ( $zone->get_zone_locations() as $location ) {
			if ( in_array( $location->type, array( 'country', 'state' ), true ) ) {
				$countries[] = strtoupper( strtok( (string) $location->code, ':' ) );
			}
		}
		return array_values( array_unique( $countries ) );
	}
}
