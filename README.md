# logillo-integration-marketplace-woocommerce

The WordPress plugin "Logillo Shipping for WooCommerce" (`logillo-shipping`).
A WooCommerce shop sells Logillo transport at its checkout — live prices of
the carriers on the shop's Logillo contract — and books its orders with
Logillo from the order screen: the label, the courier pickup, the tracking
link and the status come onto the order.

The plugin runs inside the shop's WordPress and calls the Logillo API with
the shop company's integration key; Logillo runs nothing for it. It follows
the rules every marketplace plugin follows — pricing a cart, booking an
order, labels, tracking — in `logillo-specs`:
`specs/integrations/marketplace/plugins.adoc`.
What does not depend on WordPress — the API client, parcels, collection
dates, the quotes offered, terminal lists and checks, the sync's plan — is the
shared library `logillo-library-php-marketplace`, which the PrestaShop module
uses too: the Composer package `logillo/marketplace-core`, required in
`plugin/composer.json` (`^0.1`) and pinned in `plugin/composer.lock`; the zip
carries it in `plugin/vendor/`.

To take a new library release: `cd plugin && composer update
logillo/marketplace-core`, run the smoke test, commit the lock file, release
the plugin. Dependabot (`.github/dependabot.yml`) opens a pull request for it
when the library is released.

## In WooCommerce

* **Shipping methods.** The shop adds them to its zones:
  * **Logillo courier** — delivery to the address. Its price is Logillo's
    live price (the cheapest service of each speed, only the cheapest, or
    every service; a markup in percent and a fixed amount, rounded up to a
    step; a fallback price while no Logillo price is at hand), or a price the
    shop fixes, booked at the cheapest service or the cheapest of a speed.
  * **Logillo parcel terminal** — one per network, at a price the shop fixes.
    The network list comes from Logillo's published terminal lists; saving
    checks, per country of the zone, whether the shop's contract delivers to
    the network and says so in the option's settings.
* **Network sync** (`NetworkSync.php`, `SyncPlan.php`). "Sync networks" in
  Shipping → Logillo: a zone naming countries without a courier option gets
  one first — "Courier", with the courier's own defaults (live price, the
  cheapest of each speed, no markup, no fallback), switched off, unchecked:
  a live option offers only what Logillo returns for the customer's
  address. Then, for every zone naming countries and every network with
  terminals there, one contract check per country (a parcel of the shop's
  box to the network's first terminal, never from the price cache) until one
  delivers. A network the contract delivers to and the zone has no option
  for gets one — "<network> parcel terminal", at the default parcel terminal
  price, switched off. Options are never changed, switched or removed. The
  page drives the sync one check per request (no background job), shows the
  progress, and at the end a table of zone, network and result: added,
  already there, not delivered, refused (with Logillo's reason), no answer.
  It can run only once the setup's first two steps are done, and runs by
  itself when they are (and when a key of another company is saved); a sync
  left unfinished goes on when the page opens again, and other admin pages
  show a notice meanwhile. State: the option `logillo_network_sync`.

  Each states its name, a free-from amount and whether it is taxable.
* **Terminals at checkout.** Under a chosen parcel terminal option, the
  network's terminals in the customer's country that take the cart's
  parcels, grouped by city, in one box to search and pick: a searchable
  select in the classic checkout, a combobox in the checkout block
  (`assets/terminal-block.js`, no build step; the first 100 matches show).
  Picking one prices the delivery to it; a terminal Logillo
  cannot reach is refused before the order is paid. A phone number is
  required. The terminal is kept on the order's shipping line and shown in the
  admin, the customer's order page and emails.
* **Terminal lists.** Read from the address in the settings (public storage,
  not the API): the index hourly, a list once until the index names a new
  one; the last index read is kept for when the files cannot be reached.
* **Settings** (WooCommerce → Settings → Shipping → Logillo, `SettingsPage.php`,
  section `logillo-settings` — a section named after the courier's id
  `logillo` would be saved as the courier's own settings; every field is
  stored in the option `woocommerce_logillo_settings`), laid out as the shop
  sets up (`Setup.php`): a **Setup** checklist on top — connected; collection
  address complete, or which fields are missing, each linking to its field;
  shipping options added and how many are switched on — then Connection, and
  only once Logillo accepts the key, Collection (country first; company,
  contact, phone, street, postcode, city and country required, the library's
  `SettingsRules::REQUIRED`), Shipping options (Sync networks, disabled
  until the address is complete), Parcels and Behaviour. Saving checks every
  value (the library's `SettingsRules`, the postcode by WooCommerce's format
  for the country, field by field in the page's order through
  `woocommerce_admin_settings_sanitize_option_…`): one that fails is not
  saved, the page lists it and marks the field with why. Until connected
  with a complete address the plugin offers nothing at checkout and the
  order box says what is missing instead of offering to book. The region and
  the API key: "Test connection" checks the pair before saving, and saving
  a changed key connects and names the company. Each region's API and terminal list
  addresses come with the plugin (`Regions.php`), so an update can move them; the collection place and
  contact, blank address fields taking the store address; the days to
  prepare an order, the same-day cut-off, courier pickups and their window;
  the box, the packaging weight, a product's default weight and the heaviest
  box; how long checkout waits for prices (20 seconds); whether a delivered
  order is completed; the debug log (WooCommerce → Status → Logs, source
  `logillo`).
* **Checkout.** A finished price search serves the same cart and address for
  30 minutes, and a running one is joined again for 10. The chosen quote
  rides on the order's shipping line (`_logillo_*` meta).
* **Booking.** "Book with Logillo" in the order's Logillo box, or the orders
  list's bulk action. The idempotency key is the WooCommerce order key. An
  order to a parcel terminal books the quote checked at checkout while it
  holds, else the cheapest quote for that terminal. The
  booking is written onto the order's meta and noted on the order; a refusal
  is noted with Logillo's answer.
* **Labels.** "Download label" in the order's Logillo box.
* **Tracking.** WP-Cron, hourly: up to 50 open bookings, the longest waiting
  first (`_logillo_tracking_due`). The customer's order page and emails
  carry the tracking link.
* **Updates.** The header's `Update URI` names this repository, so WordPress
  asks the plugin, not WordPress.org, for its updates (`Updater.php`, on
  WordPress's `update_plugins_github.com` and `plugins_api` filters). The
  plugin reads the newest release's `update.json`
  (`releases/latest/download/update.json`, a plain file, not GitHub's
  rate-limited API) at most every 6 hours, an hour after a failed read, and
  offers its version; WordPress shows "Update available" and "View details"
  (the changelog) and installs it — on its own where the shop turned
  auto-updates on for the plugin. The plugin leaves that choice to the shop.
* **Uninstall** removes the shop-wide settings and the hourly job; zone
  settings go with the zones' methods, and orders keep their booking.
* **Requirements:** WordPress 6.2, PHP 7.4 and WooCommerce 8.0 or newer; both
  order stores (posts and HPOS) and the cart and checkout blocks.

## Onboard a shop

1. In the operator console, the shop's company with a contract: its prices,
   its credit limit, and the limits `platform.integrations.limit.count` and
   `platform.api_keys_per_user.limit.count` of at least 1 (a company whose
   contracts state no limit allows none).
2. Invite the shop's admin.
3. The admin creates an integration under Company → Integrations with the
   role `external.logistician`, and issues its API key.
4. The shop uploads the zip (Plugins → Add New → Upload Plugin), and under
   WooCommerce → Settings → Shipping → Logillo follows the checklist: pastes
   the key and saves, fills in the collection address and saves — the sync
   then adds the options to its zones, switched off — prices and switches
   them on, and gives its products weights and sizes.

## Build

```sh
make deps   # composer install --no-dev into plugin/vendor
make zip
```

`dist/logillo-shipping-<version>.zip` is the file a shop uploads. The version
is the plugin header's `Version`; a release raises it together with
`LOGILLO_SHIPPING_VERSION`, `readme.txt`'s `Stable tag` and its changelog.

## Translations

```sh
make i18n
```

The plugin is written in English and translated into Estonian
(`plugin/languages/logillo-shipping-et.po`); WordPress picks the file of the
site's language. `make i18n` (WP-CLI in Docker, gettext on the host)
regenerates the template `logillo-shipping.pot` from the code, merges it into
each `.po`, and compiles the `.mo` and `.l10n.php` files WordPress reads —
commit all four. After changing a text in the code, run it and translate
what `msgfmt` counts as untranslated; `make release` refuses while any text is
untranslated or fuzzy. The checkout block's texts come from PHP
(`TerminalBlockIntegration::get_script_data`), so the script needs no
translation file of its own. Words follow the portal's `et.json` and
WooCommerce's own Estonian.

## Release

```sh
make release
```

Publishes GitHub release `v<version>` with two files: `logillo-shipping.zip`
(the plugin, its folder `logillo-shipping/`) and `update.json` — the version,
the zip of that exact release, the WordPress and PHP versions required and
tested, and the changelog, all read from the plugin header and `readme.txt`
(`dev/release.php`, `Release.php`). It refuses when the three versions
differ, the changelog has no entry for the version, the work is not
committed and pushed, or the version is released already. Every shop's
WordPress offers the release from then on. A release is public and reaches
every shop: run it only when the version is meant for them. The
repository must be public, for WordPress to read the release without a key.

## Test

```sh
make test   # units, parcels, collection dates, rate selection — no WordPress
make lint
```

End to end in a real browser (Playwright, `e2e/`): a fresh WordPress + WooCommerce with the plugin
installed from its zip, beside the library's stand-in API, driven as a
merchant and a customer would — connect, set up, sync, switch the options on in the zone, check out
with a parcel terminal picked by mouse, book, label, status, refusals and the
bulk action. Every push runs it on GitHub Actions (HPOS on PHP 8.3, the posts store on PHP 7.4); a failed run
keeps the screenshots, video and trace as an artifact.

```sh
make e2e                     # a fresh shop each run (Docker, Node)
AGAIN=1 KEEP=1 e2e/run.sh    # while writing tests: from the last run's snapshot, shop left up
```

The stand-in answers what a test scripts (`POST /__script`, see the library's
`dev/mock-api.php`), so each refusal path is tested, not just bookings that
work.

End to end, in a WordPress with WooCommerce and the plugin active, against
the library's `dev/mock-api.php` (its checkout next to this one), a stand-in
for the Logillo API:

```sh
php -S 0.0.0.0:9099 ../logillo-library-php-marketplace/dev/mock-api.php   # where WordPress can reach it
wp eval-file dev/smoke.php             # LOGILLO_MOCK: the mock as WordPress sees it
```

To click through a test site against the mock or Logillo's development
region, its `wp-config.php` sets:

```php
define( 'LOGILLO_SHIPPING_DEV', true );                                 // lists the Development region
define( 'LOGILLO_SHIPPING_API_BASE', 'http://localhost:9099/api/v1' );  // the mock instead of the region's API
define( 'LOGILLO_SHIPPING_LISTS_BASE', 'http://localhost:9099/lists/v1/' );
define( 'LOGILLO_SHIPPING_UPDATE_URL', 'http://localhost:9099/update.json' ); // the mock's release 9.9.9
```

The script prices a cart, books orders to addresses and to parcel terminals,
reads statuses and the label, and removes what it made. The mock also serves
terminal lists at `/lists/v1/`: set the plugin's terminal lists address to
it. A booking on Logillo's API is a real transport
order: tests book only on the mock.
