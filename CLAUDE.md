# logillo-integration-marketplace-woocommerce

The WordPress plugin "Logillo Shipping for WooCommerce" (`plugin/`, slug
`logillo-shipping`): Logillo prices at a WooCommerce checkout, booking from the
order, labels and tracking. It follows the platform-neutral rules for
marketplace plugins in `logillo-specs`,
`specs/integrations/marketplace/plugins.adoc`; WooCommerce's own behaviour is
in `README.md`.

## External references

- **WooCommerce** — shipping method API (`WC_Shipping_Method`, zones, instance
  settings), HPOS order storage and the cart and checkout blocks:
  https://developer.woocommerce.com/docs/
- **logillo-service-api** — the public API the plugin calls: tenancy parties,
  shipment pricings and quotes, shipment bookings, labels, latest statuses;
  specs in `logillo-specs` (`specs/domains/shipments/api/`).

## Notes

- PHP 7.4 syntax, WordPress coding style (tabs). The WordPress-free core is
  the Composer package `logillo/marketplace-core` (repository
  `logillo-library-php-marketplace`, namespace `Logillo\Marketplace`), required
  in `plugin/composer.json` and locked in `plugin/composer.lock`; Composer's
  autoloader loads it and `includes/`. A rule that does not depend on
  WordPress is changed in the library, released there, then taken with
  `composer update logillo/marketplace-core` and the smoke test. `make zip`
  installs `plugin/vendor/` and builds the release; `make test` covers this
  plugin's own release facts.
- Order queries work in both order stores: `wc_get_orders` with the
  `meta_key`/`meta_value`/`meta_compare`/`meta_type` shortcuts, never
  `meta_query` — the posts store drops it.
- One booking per order (the idempotency key is the WooCommerce order key)
  and one order per quote (a quote another order booked is priced again).
- Parcel terminals come from Logillo's public static lists (index + one file
  per country and network), never the API. A method stores the network's
  `key`. The checkout block sends the picks with the order (checkout extension
  data, namespace `logillo`); validation rewrites them onto the order's
  shipping lines, because a draft order from an earlier attempt keeps old ones.
- Shop-wide settings are their own Shipping section (`SettingsPage`,
  id `logillo-settings`, never `logillo`: WooCommerce saves a section named
  after a method id as that method's settings). The network sync
  (`NetworkSync`) only adds parcel terminal options, switched off; it never
  changes, switches or removes one.
- Updates come from this repository's GitHub releases (`Update URI`,
  `Updater.php`); `make release` publishes one to every shop — only on the
  user's word. The version lives in the header, `LOGILLO_SHIPPING_VERSION`
  and `readme.txt`'s `Stable tag`, with a changelog entry.
- Every text a person sees goes through `__()` with domain
  `logillo-shipping`, and has an Estonian translation: after changing texts,
  `make i18n` and fill in `plugin/languages/logillo-shipping-et.po`
  (portal `et.json` words). Never run woo-test's `docker compose run wpcli`:
  it runs the site's setup script, which resets the theme, currency and
  store address. Run WP-CLI with `docker run … wordpress:cli-php8.3 wp`.
- Never book on Logillo's API from a test: a booking is a real transport
  order. The library's `dev/mock-api.php` stands in; `dev/smoke.php` drives it
  end to end.
- Placeholder data only in examples and tests.
