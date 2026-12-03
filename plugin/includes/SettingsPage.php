<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's shop-wide settings — the connection, the collection address,
 * parcels and behaviour — as their own section, WooCommerce → Settings →
 * Shipping → Logillo, shared by the courier and the parcel terminal methods.
 * Every field is stored in one option, Settings::OPTION.
 *
 * The section's id differs from the courier method's: WooCommerce saves a
 * section named after a shipping method as that method's own settings.
 */
final class SettingsPage {
	const SECTION = 'logillo-settings';

	public static function register() {
		add_filter( 'woocommerce_get_sections_shipping', array( self::class, 'sections' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( self::class, 'settings' ), 10, 2 );
		add_action( 'woocommerce_admin_field_logillo_test', array( self::class, 'test_button' ) );
		add_action( 'woocommerce_update_options_shipping', array( self::class, 'saved' ) );
		add_action( 'wp_ajax_logillo_test_connection', array( self::class, 'ajax_test_connection' ) );
	}

	/** The section's address in the admin. */
	public static function url() {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION );
	}

	public static function sections( $sections ) {
		$sections[ self::SECTION ] = __( 'Logillo', 'logillo-shipping' );
		return $sections;
	}

	public static function settings( $settings, $section ) {
		return self::SECTION === $section ? self::fields() : $settings;
	}

	/** After the section is saved: the region may have changed, and the key with it. */
	public static function saved() {
		global $current_section;
		if ( self::SECTION !== $current_section ) {
			return;
		}
		delete_transient( Terminals::INDEX_CACHE );
		delete_option( Terminals::INDEX_KEPT );
		$before = Settings::get()['party_id'];
		self::connect();
		$after = Settings::get()['party_id'];
		// A key for another company — the first one too — syncs the networks
		// once; the page runs it as it loads.
		if ( '' !== $after && $after !== $before ) {
			NetworkSync::start();
		}
	}

	private static function field( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	private static function fields() {
		$settings  = Settings::get();
		$connected = '' !== $settings['party_name']
			/* translators: %s: the company the API key belongs to */
			? sprintf( __( 'Connected to %s.', 'logillo-shipping' ), $settings['party_name'] )
			: __( 'Not connected yet: save a key to connect.', 'logillo-shipping' );
		$text      = static function ( $key, $title, $type = 'text', $desc = '', array $more = array() ) {
			return array(
				'id'    => self::field( $key ),
				'title' => $title,
				'type'  => $type,
				'desc'  => $desc,
			) + $more;
		};
		$check     = static function ( $key, $title, $label, $tip = '' ) {
			return array(
				'id'       => self::field( $key ),
				'title'    => $title,
				'type'     => 'checkbox',
				'desc'     => $label,
				'desc_tip' => $tip,
			);
		};
		return array(
			array(
				'id'    => 'logillo_intro',
				'title' => __( 'Logillo', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'Shared by the Logillo courier and Logillo parcel terminal methods you add to your shipping zones.', 'logillo-shipping' ),
			),
			array( 'id' => 'logillo_intro', 'type' => 'sectionend' ),

			array(
				'id'    => 'logillo_connection',
				'title' => __( 'Connection', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'Create an integration under Company → Integrations in the Logillo portal, give it an API key, and paste the key here.', 'logillo-shipping' ),
			),
			$text( 'api_key', __( 'API key', 'logillo-shipping' ), 'password', $connected ),
			$text( 'region', __( 'Region', 'logillo-shipping' ), 'select', __( 'The Logillo region your company is in. Logillo tells you which.', 'logillo-shipping' ), array( 'options' => Regions::options(), 'default' => Regions::DEFAULT_REGION ) ),
			array(
				'id'        => 'logillo_test',
				'title'     => __( 'Check the key', 'logillo-shipping' ),
				'type'      => 'logillo_test',
				'is_option' => false,
			),
			array( 'id' => 'logillo_connection', 'type' => 'sectionend' ),

			array(
				'id'    => 'logillo_networks',
				'title' => __( 'Parcel terminal networks', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'Your shipping zones offer Logillo as a "Logillo courier" option, at Logillo\'s live price, and a "Logillo parcel terminal" option per network, at a price you fix. The sync adds them for you.', 'logillo-shipping' ),
			),
			$text( 'terminal_default_price', __( 'Default parcel terminal price', 'logillo-shipping' ), 'text', __( 'The price of an option the sync adds, until you change it there.', 'logillo-shipping' ), array( 'default' => '0' ) ),
			array(
				'id'        => 'logillo_sync',
				'title'     => __( 'Sync with your contract', 'logillo-shipping' ),
				'type'      => 'logillo_sync',
				'is_option' => false,
			),
			array( 'id' => 'logillo_networks', 'type' => 'sectionend' ),

			array(
				'id'    => 'logillo_collection',
				'title' => __( 'Collection', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'Where carriers collect your parcels. Blank address fields take the store address from WooCommerce → Settings → General. Carriers need a contact phone to book.', 'logillo-shipping' ),
			),
			$text( 'pickup_company', __( 'Company', 'logillo-shipping' ) ),
			$text( 'pickup_contact_name', __( 'Contact person', 'logillo-shipping' ) ),
			$text( 'pickup_phone', __( 'Contact phone', 'logillo-shipping' ) ),
			$text( 'pickup_email', __( 'Contact email', 'logillo-shipping' ), 'email' ),
			$text( 'pickup_street1', __( 'Street', 'logillo-shipping' ) ),
			$text( 'pickup_street2', __( 'Street, second line', 'logillo-shipping' ) ),
			$text( 'pickup_city', __( 'City', 'logillo-shipping' ) ),
			$text( 'pickup_postcode', __( 'Postcode', 'logillo-shipping' ) ),
			$text( 'pickup_country', __( 'Country code', 'logillo-shipping' ), 'text', __( 'Two letters, such as EE.', 'logillo-shipping' ) ),
			$text( 'handling_days', __( 'Days to prepare an order', 'logillo-shipping' ), 'number', __( 'Working days between the order and its collection.', 'logillo-shipping' ), array( 'default' => '0' ) ),
			$text( 'cutoff_time', __( 'Same-day cut-off', 'logillo-shipping' ), 'text', __( 'Orders after this time (HH:MM) are collected on the next working day.', 'logillo-shipping' ), array( 'default' => '14:00' ) ),
			$check( 'register_pickup', __( 'Courier pickup', 'logillo-shipping' ), __( 'Order the courier with the booking', 'logillo-shipping' ), __( 'For services the courier collects on request. Leave it off when you hand parcels in yourself or have a regular pickup.', 'logillo-shipping' ) ) + array( 'default' => 'yes' ),
			$text( 'pickup_from', __( 'Parcels ready from', 'logillo-shipping' ), 'text', '', array( 'default' => '09:00' ) ),
			$text( 'pickup_to', __( 'Collect by', 'logillo-shipping' ), 'text', '', array( 'default' => '17:00' ) ),
			array( 'id' => 'logillo_collection', 'type' => 'sectionend' ),

			array(
				'id'    => 'logillo_parcels',
				'title' => __( 'Parcels', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'An order ships as one box, grown to fit its largest product, split into more boxes when it is heavier than the limit. Give your products weights and sizes for the best prices.', 'logillo-shipping' ),
			),
			$text( 'box_length', __( 'Box length, cm', 'logillo-shipping' ), 'number', '', array( 'default' => '30' ) ),
			$text( 'box_width', __( 'Box width, cm', 'logillo-shipping' ), 'number', '', array( 'default' => '20' ) ),
			$text( 'box_height', __( 'Box height, cm', 'logillo-shipping' ), 'number', '', array( 'default' => '15' ) ),
			$text( 'packaging_weight', __( 'Packaging weight per box, kg', 'logillo-shipping' ), 'text', '', array( 'default' => '0.2' ) ),
			$text( 'default_weight', __( 'Weight of a product without one, kg', 'logillo-shipping' ), 'text', '', array( 'default' => '0.5' ) ),
			$text( 'max_parcel_weight', __( 'Heaviest box, kg', 'logillo-shipping' ), 'text', '', array( 'default' => '25' ) ),
			array( 'id' => 'logillo_parcels', 'type' => 'sectionend' ),

			array(
				'id'    => 'logillo_behaviour',
				'title' => __( 'Behaviour', 'logillo-shipping' ),
				'type'  => 'title',
			),
			$text( 'quote_timeout', __( 'Wait for prices, seconds', 'logillo-shipping' ), 'number', __( 'How long checkout waits for the carriers. Most answer within 10 seconds.', 'logillo-shipping' ), array( 'default' => '20' ) ),
			$check( 'complete_on_delivery', __( 'Delivered orders', 'logillo-shipping' ), __( 'Mark the order completed when the carrier delivers it', 'logillo-shipping' ) ) + array( 'default' => 'no' ),
			$check( 'debug', __( 'Debug log', 'logillo-shipping' ), __( 'Log price searches and bookings', 'logillo-shipping' ), __( 'In WooCommerce → Status → Logs, source "logillo". Errors are always logged.', 'logillo-shipping' ) ) + array( 'default' => 'no' ),
			array( 'id' => 'logillo_behaviour', 'type' => 'sectionend' ),
		);
	}

	/** The "Test connection" button: checks the key and region as entered, before they are saved. */
	public static function test_button( $field ) {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<button type="button" class="button" id="logillo-test-connection"><?php esc_html_e( 'Test connection', 'logillo-shipping' ); ?></button>
				<span id="logillo-test-result" style="margin-left:8px"></span>
				<script>
				( function ( $ ) {
					$( '#logillo-test-connection' ).on( 'click', function () {
						var $result = $( '#logillo-test-result' ).text( <?php echo wp_json_encode( __( 'Checking…', 'logillo-shipping' ) ); ?> ).css( 'color', '' );
						$.post( ajaxurl, {
							action: 'logillo_test_connection',
							_wpnonce: <?php echo wp_json_encode( wp_create_nonce( 'logillo_test_connection' ) ); ?>,
							api_key: $( document.getElementById( <?php echo wp_json_encode( self::field( 'api_key' ) ); ?> ) ).val(),
							region: $( document.getElementById( <?php echo wp_json_encode( self::field( 'region' ) ); ?> ) ).val()
						} ).done( function ( response ) {
							$result.text( response && response.data ? response.data : '' ).css( 'color', response && response.success ? '#007017' : '#b32d2e' );
						} ).fail( function () {
							$result.text( <?php echo wp_json_encode( __( 'The check could not run.', 'logillo-shipping' ) ); ?> ).css( 'color', '#b32d2e' );
						} );
					} );
				}( jQuery ) );
				</script>
			</td>
		</tr>
		<?php
	}

	/** Answers the "Test connection" button. */
	public static function ajax_test_connection() {
		check_ajax_referer( 'logillo_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'You may not manage WooCommerce.', 'logillo-shipping' ), 403 );
		}
		$key    = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$region = Regions::key( isset( $_POST['region'] ) ? sanitize_key( wp_unslash( $_POST['region'] ) ) : '' );
		if ( '' === $key ) {
			wp_send_json_error( __( 'Paste the API key first.', 'logillo-shipping' ) );
		}
		$name = Regions::options()[ $region ];
		try {
			$company = Plugin::client( Regions::api_base( $region ), $key )->own_company();
			if ( ! is_array( $company ) || empty( $company['id'] ) ) {
				wp_send_json_error( __( 'The key belongs to no company in Logillo.', 'logillo-shipping' ) );
			}
			$company_name = isset( $company['legalEntity']['name'] ) ? (string) $company['legalEntity']['name'] : (string) $company['id'];
			/* translators: 1: the company the key belongs to, 2: a Logillo region */
			wp_send_json_success( sprintf( __( 'Connected to %1$s in %2$s.', 'logillo-shipping' ), $company_name, $name ) );
		} catch ( ApiError $e ) {
			if ( 401 === $e->http_status || 403 === $e->http_status ) {
				/* translators: %s: a Logillo region */
				wp_send_json_error( sprintf( __( "This key isn't accepted in %s. Check the region and the key.", 'logillo-shipping' ), $name ) );
			}
			/* translators: %s: what Logillo answered */
			wp_send_json_error( sprintf( __( 'Logillo could not be reached: %s', 'logillo-shipping' ), $e->describe() ) );
		}
	}

	/** Connects the saved key, keeping the company it acts for. */
	public static function connect() {
		$settings = Settings::get();
		if ( '' === trim( $settings['api_key'] ) ) {
			Settings::update( array( 'party_id' => '', 'party_name' => '' ) );
			return;
		}
		try {
			$company = Plugin::api()->own_company();
			if ( ! is_array( $company ) || empty( $company['id'] ) ) {
				throw new ApiError( 'NO_COMPANY', __( 'The key belongs to no company in Logillo.', 'logillo-shipping' ) );
			}
			$name = isset( $company['legalEntity']['name'] ) ? (string) $company['legalEntity']['name'] : (string) $company['id'];
			Settings::update( array( 'party_id' => (string) $company['id'], 'party_name' => $name ) );
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				/* translators: %s: the company the API key belongs to */
				\WC_Admin_Settings::add_message( sprintf( __( 'Connected to Logillo as %s.', 'logillo-shipping' ), $name ) );
			}
		} catch ( ApiError $e ) {
			Settings::update( array( 'party_id' => '', 'party_name' => '' ) );
			Plugin::log( 'Connecting the key failed: ' . $e->describe(), 'error' );
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				/* translators: %s: what Logillo answered */
				\WC_Admin_Settings::add_error( sprintf( __( 'Logillo did not accept the key: %s', 'logillo-shipping' ), $e->describe() ) );
			}
		}
	}
}
