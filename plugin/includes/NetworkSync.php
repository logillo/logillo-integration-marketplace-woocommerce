<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\PriceRequest;
use Logillo\Marketplace\SyncPlan;

defined( 'ABSPATH' ) || exit;

/**
 * Sets the shop's shipping options up from its Logillo contract: every
 * shipping zone naming countries without a courier option gets one —
 * "Courier", at Logillo's live price — and for every network with terminals
 * in the zone's countries, a network the contract delivers to and the zone
 * has no option for gets one — named after the network, at the default
 * parcel terminal price. Each is added switched off for the shop to review.
 * It never changes, switches or removes an option. Runs once after a key connects to another company, and when the
 * shop presses "Sync networks" (Shipping → Logillo).
 *
 * The admin page drives it one check per request (step), so no request
 * waits on more than one price search and no background job is needed; the
 * page shows the progress and, at the end, what each zone and network came
 * to. A sync left unfinished goes on when the page is opened again.
 */
final class NetworkSync {
	const STATE = 'logillo_network_sync';
	const LOCK  = 'logillo_network_sync_lock';
	const NONCE = 'logillo_network_sync';

	public static function register() {
		add_action( 'woocommerce_admin_field_logillo_sync', array( self::class, 'render' ) );
		add_action( 'wp_ajax_logillo_sync_start', array( self::class, 'ajax_start' ) );
		add_action( 'wp_ajax_logillo_sync_step', array( self::class, 'ajax_step' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Plans a new sync of every zone; the page then runs it. Without a full
	 * collection address every check would be refused, so the sync waits for
	 * one.
	 */
	public static function start() {
		if ( PriceRequest::missing_pickup( Settings::get() ) ) {
			update_option( self::STATE, array( 'status' => 'blank', 'started' => time(), 'finished' => 0, 'tasks' => array() ), false );
			return;
		}
		$networks = array();
		$zones    = array();
		foreach ( class_exists( 'WC_Shipping_Zones' ) ? \WC_Shipping_Zones::get_zones() : array() as $zone ) {
			$countries = array();
			foreach ( $zone['zone_locations'] as $location ) {
				if ( in_array( $location->type, array( 'country', 'state' ), true ) ) {
					$countries[] = strtoupper( (string) strtok( (string) $location->code, ':' ) );
				}
			}
			$countries = array_values( array_unique( $countries ) );
			foreach ( $countries as $country ) {
				if ( ! isset( $networks[ $country ] ) ) {
					$networks[ $country ] = Terminals::networks( $country );
				}
			}
			$zones[] = array(
				'id'        => (int) $zone['id'],
				'name'      => (string) $zone['zone_name'],
				'countries' => $countries,
				'keys'      => self::zone_keys( (int) $zone['id'] ),
				'courier'   => self::zone_has_courier( (int) $zone['id'] ),
			);
		}
		update_option(
			self::STATE,
			array(
				'status'   => 'running',
				'started'  => time(),
				'finished' => 0,
				'tasks'    => SyncPlan::tasks( $zones, $networks ),
			),
			false
		);
	}

	/** Runs the sync's next check, or ends the sync when none is left. */
	public static function step() {
		$state = self::state();
		if ( 'running' !== ( $state['status'] ?? '' ) || get_transient( self::LOCK ) ) {
			return $state;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );
		$index = SyncPlan::next( $state['tasks'] );
		if ( null === $index ) {
			$state['status']   = 'done';
			$state['finished'] = time();
		} else {
			$task = $state['tasks'][ $index ];
			if ( 'courier' === $task['kind'] ) {
				$task = self::create_courier( $task );
			} else {
				list( $found, $reason ) = TerminalMethod::check_network( $task['countries'][ $task['next'] ], $task['key'] );
				$task                   = SyncPlan::advance( $task, $found, $reason );
				if ( 'deliver' === $task['outcome'] ) {
					$task = self::create( $task );
				}
			}
			$state['tasks'][ $index ] = $task;
			if ( null === SyncPlan::next( $state['tasks'] ) ) {
				$state['status']   = 'done';
				$state['finished'] = time();
			}
		}
		update_option( self::STATE, $state, false );
		delete_transient( self::LOCK );
		return $state;
	}

	/** Adds the zone's option for the network, switched off, unless the zone has one by now. */
	private static function create( array $task ) {
		if ( in_array( $task['key'], self::zone_keys( $task['zone_id'] ), true ) ) {
			$task['outcome'] = 'exists';
			return $task;
		}
		$zone        = new \WC_Shipping_Zone( $task['zone_id'] );
		$instance_id = (int) $zone->add_shipping_method( TerminalMethod::ID );
		if ( ! $instance_id ) {
			$task['outcome'] = 'not_added';
			return $task;
		}
		$option = 'woocommerce_' . TerminalMethod::ID . '_' . $instance_id . '_settings';
		update_option(
			$option,
			array(
				/* translators: %s: a parcel terminal network's name */
				'title'      => sprintf( __( '%s parcel terminal', 'logillo-shipping' ), $task['network'] ),
				'network'    => $task['key'],
				'cost'       => (string) wc_format_decimal( Settings::get()['terminal_default_price'] ),
				'free_from'  => '',
				'tax_status' => 'taxable',
			),
			'yes'
		);
		TerminalMethod::keep_checks( $option, $task['seen'] );
		self::switch_off( $instance_id, TerminalMethod::ID, $task['zone_id'] );
		$task['outcome']     = 'created';
		$task['instance_id'] = $instance_id;
		return $task;
	}

	/**
	 * Adds the zone's courier option, switched off, unless the zone has one
	 * by now: "Courier", with the option's own defaults — Logillo's live
	 * price, the cheapest of each speed, no markup and no fallback price.
	 */
	private static function create_courier( array $task ) {
		if ( self::zone_has_courier( $task['zone_id'] ) ) {
			$task['outcome'] = 'exists';
			return $task;
		}
		$zone        = new \WC_Shipping_Zone( $task['zone_id'] );
		$instance_id = (int) $zone->add_shipping_method( Plugin::METHOD_ID );
		if ( ! $instance_id ) {
			$task['outcome'] = 'not_added';
			return $task;
		}
		$settings = array();
		foreach ( ( new ShippingMethod() )->get_instance_form_fields() as $key => $field ) {
			if ( isset( $field['default'] ) ) {
				$settings[ $key ] = $field['default'];
			}
		}
		$settings['title'] = __( 'Courier', 'logillo-shipping' );
		update_option( 'woocommerce_' . Plugin::METHOD_ID . '_' . $instance_id . '_settings', $settings, 'yes' );
		self::switch_off( $instance_id, Plugin::METHOD_ID, $task['zone_id'] );
		$task['outcome']     = 'created';
		$task['instance_id'] = $instance_id;
		return $task;
	}

	/** Switches an option off, as the zone screen's switch does: the shop reviews it first. */
	private static function switch_off( $instance_id, $method_id, $zone_id ) {
		global $wpdb;
		$wpdb->update( "{$wpdb->prefix}woocommerce_shipping_zone_methods", array( 'is_enabled' => 0 ), array( 'instance_id' => $instance_id ) );
		do_action( 'woocommerce_shipping_zone_method_status_toggled', $instance_id, $method_id, $zone_id, 0 );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/** Whether a zone has a courier option, switched on or off. */
	private static function zone_has_courier( $zone_id ) {
		foreach ( ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods( false ) as $method ) {
			if ( $method instanceof ShippingMethod ) {
				return true;
			}
		}
		return false;
	}

	/** The networks a zone has a parcel terminal option for, switched on or off. */
	private static function zone_keys( $zone_id ) {
		$keys = array();
		foreach ( ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods( false ) as $method ) {
			if ( $method instanceof TerminalMethod ) {
				$keys[] = (string) $method->get_option( 'network', '' );
			}
		}
		return $keys;
	}

	/** The state as the page shows it while the sync runs. */
	private static function payload( array $state ) {
		$tasks           = isset( $state['tasks'] ) ? $state['tasks'] : array();
		list( $n, $all ) = SyncPlan::progress( $tasks );
		$text            = __( 'Sync finished.', 'logillo-shipping' );
		$index           = SyncPlan::next( $tasks );
		if ( 'running' === ( $state['status'] ?? '' ) && null !== $index ) {
			$task = $tasks[ $index ];
			$text = 'courier' === $task['kind']
				/* translators: 1: a shipping zone, 2: tasks done, 3: all tasks */
				? sprintf( __( 'Adding a courier option to %1$s — %2$d of %3$d…', 'logillo-shipping' ), $task['zone'], $n + 1, $all )
				/* translators: 1: a network, 2: a country code, 3: a shipping zone, 4: tasks done, 5: all tasks */
				: sprintf( __( 'Checking %1$s in %2$s for %3$s — %4$d of %5$d…', 'logillo-shipping' ), $task['network'], $task['countries'][ $task['next'] ], $task['zone'], $n + 1, $all );
		}
		return array(
			'running' => 'running' === ( $state['status'] ?? '' ),
			'text'    => $text,
		);
	}

	private static function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'You may not manage WooCommerce.', 'logillo-shipping' ), 403 );
		}
		if ( '' === Settings::get()['party_id'] ) {
			wp_send_json_error( __( 'Connect a Logillo API key first.', 'logillo-shipping' ) );
		}
	}

	public static function ajax_start() {
		self::guard();
		if ( 'running' !== ( self::state()['status'] ?? '' ) ) {
			self::start();
		}
		wp_send_json_success( self::payload( self::state() ) );
	}

	public static function ajax_step() {
		self::guard();
		wp_send_json_success( self::payload( self::step() ) );
	}

	/** Elsewhere in the admin: a sync waits for the Logillo page to run it. */
	public static function notice() {
		global $current_section;
		if ( ! current_user_can( 'manage_woocommerce' ) || 'running' !== ( self::state()['status'] ?? '' ) || SettingsPage::SECTION === $current_section ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Logillo is syncing your parcel terminal networks.', 'logillo-shipping' ),
			esc_url( SettingsPage::url() ),
			esc_html__( 'Open Shipping → Logillo to finish it.', 'logillo-shipping' )
		);
	}

	/** The "Sync networks" button, the progress, and the last sync's results. */
	public static function render( $field ) {
		$state   = self::state();
		$payload = self::payload( $state );
		$tasks   = isset( $state['tasks'] ) ? $state['tasks'] : array();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<button type="button" class="button" id="logillo-sync"<?php disabled( ! Setup::ready() ); ?>><?php esc_html_e( 'Sync networks', 'logillo-shipping' ); ?></button>
				<p class="description"><?php esc_html_e( 'Adds a courier option to each zone without one, and a parcel terminal option for each network your Logillo contract delivers to, at the default price — switched off, for you to review. Options you have are never changed.', 'logillo-shipping' ); ?></p>
				<p id="logillo-sync-status"><strong>
				<?php
				if ( ! Setup::ready() ) {
					esc_html_e( 'Sync networks opens once the collection address is complete.', 'logillo-shipping' );
				} elseif ( 'blank' === ( $state['status'] ?? '' ) ) {
					esc_html_e( 'Fill in the collection address first — street, city, postcode and country code under Collection — and save; then sync.', 'logillo-shipping' );
				} elseif ( $payload['running'] ) {
					echo esc_html( $payload['text'] );
				} elseif ( ! empty( $state['finished'] ) ) {
					/* translators: %s: when the last sync finished */
					echo esc_html( sprintf( __( 'Last synced %s.', 'logillo-shipping' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished'] ) ) );
				} else {
					esc_html_e( 'Not synced yet.', 'logillo-shipping' );
				}
				?>
				</strong></p>
				<?php if ( ! $payload['running'] && ! empty( $state['finished'] ) ) : ?>
					<?php if ( ! $tasks ) : ?>
						<p><?php esc_html_e( 'None of your shipping zones names a country.', 'logillo-shipping' ); ?></p>
					<?php else : ?>
						<table class="widefat striped" style="max-width:900px">
							<thead><tr>
								<th><?php esc_html_e( 'Zone', 'logillo-shipping' ); ?></th>
								<th><?php esc_html_e( 'Option', 'logillo-shipping' ); ?></th>
								<th><?php esc_html_e( 'Result', 'logillo-shipping' ); ?></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $tasks as $task ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&zone_id=' . (int) $task['zone_id'] ) ); ?>"><?php echo esc_html( $task['zone'] ); ?></a></td>
									<td><?php echo esc_html( ( 'courier' === $task['kind'] ? __( 'Courier', 'logillo-shipping' ) : $task['network'] ) . ' (' . implode( ', ', $task['countries'] ) . ')' ); ?></td>
									<td><?php echo wp_kses_post( self::result( $task ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				<?php endif; ?>
				<script>
				( function ( $ ) {
					var nonce = <?php echo wp_json_encode( wp_create_nonce( self::NONCE ) ); ?>;
					var page = <?php echo wp_json_encode( SettingsPage::url() ); ?>;
					var failed = <?php echo wp_json_encode( __( 'The sync stopped. Press Sync networks to go on.', 'logillo-shipping' ) ); ?>;
					var $button = $( '#logillo-sync' ), $status = $( '#logillo-sync-status strong' );
					function answer( action ) {
						$.post( ajaxurl, { action: action, _wpnonce: nonce } ).done( function ( response ) {
							if ( ! response || ! response.success ) {
								$status.text( response && response.data ? response.data : failed );
								$button.prop( 'disabled', false );
								return;
							}
							$status.text( response.data.text );
							if ( response.data.running ) {
								answer( 'logillo_sync_step' );
							} else {
								window.location.href = page;
							}
						} ).fail( function () {
							$status.text( failed );
							$button.prop( 'disabled', false );
						} );
					}
					$button.on( 'click', function () {
						$button.prop( 'disabled', true );
						answer( 'logillo_sync_start' );
					} );
					<?php if ( $payload['running'] ) : ?>
					$button.prop( 'disabled', true );
					answer( 'logillo_sync_step' );
					<?php endif; ?>
				}( jQuery ) );
				</script>
			</td>
		</tr>
		<?php
	}

	/** What a zone and network came to, for the results table. */
	private static function result( array $task ) {
		if ( 'courier' === $task['kind'] ) {
			if ( 'created' === $task['outcome'] ) {
				return __( '<strong>Added</strong> “Courier”, switched off — set your markup and switch it on in the zone.', 'logillo-shipping' );
			}
			return 'exists' === $task['outcome']
				? esc_html__( 'The zone has a courier option already.', 'logillo-shipping' )
				: esc_html__( 'Could not be added. Sync again.', 'logillo-shipping' );
		}
		switch ( $task['outcome'] ) {
			case 'created':
				/* translators: %s: a parcel terminal network's name */
				$name = sprintf( __( '%s parcel terminal', 'logillo-shipping' ), $task['network'] );
				/* translators: %s: the option's name */
				return sprintf( __( '<strong>Added</strong> “%s”, switched off — set its price and switch it on in the zone.', 'logillo-shipping' ), esc_html( $name ) );
			case 'exists':
				return esc_html__( 'The zone has an option for it already.', 'logillo-shipping' );
			case SyncPlan::UNAVAILABLE:
				return esc_html__( 'Your Logillo contract does not deliver to it. Ask Logillo to add it.', 'logillo-shipping' );
			case SyncPlan::REFUSED:
				/* translators: %s: what Logillo answered */
				return esc_html( sprintf( __( 'Logillo refused the check: %s', 'logillo-shipping' ), isset( $task['reason'] ) ? $task['reason'] : '' ) );
			case 'not_added':
				return esc_html__( 'WooCommerce did not add the option. Sync again.', 'logillo-shipping' );
			default:
				return esc_html__( 'Logillo did not answer. Sync again later.', 'logillo-shipping' );
		}
	}
}
