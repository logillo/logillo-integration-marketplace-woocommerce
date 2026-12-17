#!/bin/sh
# Installs the end-to-end shop: WordPress, WooCommerce (Estonia, EUR, cash on
# delivery, block checkout), one product with a weight and size, a shipping
# zone for Estonia, and the plugin from dist/. Order storage by E2E_HPOS.
set -e
cd /var/www/html

until wp core version > /dev/null 2>&1; do sleep 2; done
wp core install --url="http://localhost:${E2E_PORT}" --title="E2E Shop" \
	--admin_user=admin --admin_password="${E2E_ADMIN_PASSWORD}" --admin_email=admin@example.com --skip-email
# An image for an older PHP ships an older WordPress: bring it to the newest
# that PHP runs, as the shop's own host would.
wp core update > /dev/null
wp core update-db > /dev/null
wp option update timezone_string "Europe/Tallinn"

if [ "${E2E_WC_VERSION}" = "latest" ]; then
	wp plugin install woocommerce --activate
else
	wp plugin install woocommerce --version="${E2E_WC_VERSION}" --activate
fi
# Order storage, chosen before any order exists.
if [ "${E2E_HPOS}" = "yes" ]; then
	wp wc hpos sync > /dev/null
	wp wc hpos enable
else
	wp wc hpos disable 2>/dev/null || wp option update woocommerce_custom_orders_table_enabled no
fi
# WooCommerce sends the first admin page after its activation to its setup
# wizard; WP-CLI stops quietly at that redirect. The shop skips the wizard.
wp transient delete _wc_activation_redirect > /dev/null 2>&1 || true
wp option update woocommerce_coming_soon no
wp option update woocommerce_store_address "Example street 1"
wp option update woocommerce_store_city "Tallinn"
wp option update woocommerce_store_postcode "10111"
wp option update woocommerce_default_country "EE"
wp option update woocommerce_currency "EUR"
wp option update woocommerce_calc_taxes no
wp option update woocommerce_allow_tracking no
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_cod_settings '{"enabled":"yes","title":"Cash on delivery"}' --format=json

wp wc product create --user=admin --name="Example mug" --regular_price=12 --weight=0.5 \
	--dimensions='{"length":"12","width":"10","height":"10"}' --status=publish --porcelain > /dev/null
ZONE=$(wp wc shipping_zone create --user=admin --name="Estonia" --porcelain)
wp wc shipping_zone_location update "${ZONE}" --user=admin --body='[{"code":"EE","type":"country"}]' > /dev/null 2>&1 || \
	wp eval "\$z = new WC_Shipping_Zone( ${ZONE} ); \$z->add_location( 'EE', 'country' ); \$z->save();"

PLUGIN=$(ls -t /dist/logillo-shipping-*.zip | head -1)
wp plugin install "${PLUGIN}" --activate
wp plugin list --fields=name,status,version
wp plugin is-active logillo-shipping || { echo "e2e: the plugin is not active" >&2; exit 1; }
echo "e2e shop ready: http://localhost:${E2E_PORT} with $(basename "${PLUGIN}")"
