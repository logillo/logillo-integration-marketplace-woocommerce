<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ContractCheck;
use Logillo\Marketplace\SyncPlan;
use Logillo\Marketplace\TerminalCheck;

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
		$this->method_description = __( 'Delivery to a parcel terminal of one network, at a price you fix. The customer picks the terminal at checkout. Add one for each network you offer; the connection and collection address are under Shipping → Logillo.', 'logillo-shipping' );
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

	/** Saves the settings, then checks whether the shop's contract delivers to the network. */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$this->check_contract();
		return $saved;
	}

	public function calculate_shipping( $package = array() ) {
		$settings = Settings::get();
		$key      = (string) $this->get_option( 'network', '' );
		$cost     = trim( (string) $this->get_option( 'cost', '' ) );
		$country  = isset( $package['destination']['country'] ) ? strtoupper( (string) $package['destination']['country'] ) : '';
		if ( ! Setup::ready() || '' === $key || '' === $cost || '' === $country ) {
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
	 * Whether the shop's contract delivers to the network in the country:
	 * one parcel of the shop's default box priced to the network's first
	 * terminal there, always asking Logillo. Returns the finding —
	 * SyncPlan::AVAILABLE, UNAVAILABLE, REFUSED (with Logillo's reason, the
	 * second value), or NO_ANSWER when Logillo could not be reached or did not
	 * answer in time.
	 */
	public static function check_network( $country, $key ) {
		$settings = Settings::get();
		$points   = Terminals::points( $country, $key );
		if ( ! $points ) {
			return array( SyncPlan::UNAVAILABLE, '' );
		}
		$request = Quoter::request_for_default_parcel( $settings, (string) $points[0]['placeId'] );
		if ( ! $request ) {
			return array( SyncPlan::UNAVAILABLE, '' );
		}
		$check = TerminalCheck::run( Quoter::search(), $request, (string) $points[0]['id'], get_woocommerce_currency(), max( 3, (int) $settings['quote_timeout'] ), false );
		return array( TerminalCheck::finding( $check ), TerminalCheck::reason( $check ) );
	}

	/** Checks the network in each country of the zone and keeps what Logillo answered on the option. */
	private function check_contract() {
		$key = (string) $this->get_option( 'network', '' );
		if ( '' === $key || '' === Settings::get()['party_id'] ) {
			return;
		}
		$countries = $this->zone_countries();
		if ( ! $countries ) {
			$network   = Terminals::all_networks();
			$countries = isset( $network[ $key ] ) ? array_keys( $network[ $key ]['countries'] ) : array();
		}
		$found = array();
		foreach ( $countries as $country ) {
			if ( Terminals::points( $country, $key ) ) {
				$found[ $country ] = self::check_network( $country, $key )[0];
			}
		}
		self::keep_checks( $this->get_instance_option_key(), $found );
	}

	/**
	 * Keeps checks on an option's settings: country => SyncPlan's finding. A
	 * check without an answer keeps the country's last answer.
	 */
	public static function keep_checks( $option_key, array $found ) {
		$settings = get_option( $option_key, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$records  = ContractCheck::records( isset( $settings['contract'] ) ? $settings['contract'] : array() );
		foreach ( $found as $country => $status ) {
			$check               = in_array( $status, array( SyncPlan::NO_ANSWER, SyncPlan::REFUSED ), true ) ? array( 'status' => TerminalCheck::PENDING, 'error' => true ) : array( 'status' => $status );
			$records[ $country ] = ContractCheck::after( isset( $records[ $country ] ) ? $records[ $country ] : null, $check, time() );
		}
		$settings['contract'] = $records;
		update_option( $option_key, $settings, 'yes' );
	}

	private function check_description( array $saved ) {
		$records = ContractCheck::records( isset( $saved['contract'] ) ? $saved['contract'] : array() );
		if ( ! $records ) {
			return __( 'Saving checks whether your Logillo contract delivers to this network.', 'logillo-shipping' );
		}
		$lines = array();
		foreach ( $records as $country => $record ) {
			$when = empty( $record['at'] ) ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $record['at'] );
			if ( ContractCheck::offered( $record ) ) {
				/* translators: 1: a country code, 2: when Logillo answered */
				$lines[] = sprintf( __( '%1$s: your Logillo contract delivers to this network (checked %2$s).', 'logillo-shipping' ), $country, $when );
			} elseif ( TerminalCheck::UNAVAILABLE === $record['status'] ) {
				/* translators: 1: a country code, 2: when Logillo answered */
				$lines[] = sprintf( __( '%1$s: your Logillo contract has no service delivering to this network (checked %2$s). Customers who pick its terminals are asked for another; ask Logillo to add it.', 'logillo-shipping' ), $country, $when );
			} else {
				/* translators: %s: a country code */
				$lines[] = sprintf( __( '%s: Logillo has not answered yet; save again to check.', 'logillo-shipping' ), $country );
			}
		}
		return implode( '<br>', array_map( 'esc_html', $lines ) );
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
