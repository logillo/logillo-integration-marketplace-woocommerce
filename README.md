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

## In WooCommerce

* **Shipping zones.** "Logillo" is a shipping method the shop adds to its
  zones. Each zone states the rates' title; what it offers — the cheapest
  service of each speed, only the cheapest, or every service; the markup, a
  percentage and a fixed amount, and the step the price is rounded up to;
  the order amount from which the cheapest rate is free; a fallback price
  while no Logillo price is at hand; and whether the rate is taxable.
* **Settings** (WooCommerce → Settings → Shipping → Logillo): the API key and
  address — saving connects and names the company; the collection place and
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
  list's bulk action. The idempotency key is the WooCommerce order key. The
  booking is written onto the order's meta and noted on the order; a refusal
  is noted with Logillo's answer.
* **Labels.** "Download label" in the order's Logillo box.
* **Tracking.** WP-Cron, hourly: up to 50 open bookings, the longest waiting
  first (`_logillo_tracking_due`). The customer's order page and emails
  carry the tracking link.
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
4. The shop uploads the zip (Plugins → Add New → Upload Plugin), pastes the
   key under WooCommerce → Settings → Shipping → Logillo, checks the
   collection address and phone, adds "Logillo" to its shipping zones, and
   gives its products weights and sizes.

## Build

```sh
make zip
```

`dist/logillo-shipping-<version>.zip` is the file a shop uploads. The version
is the plugin header's `Version`; a release raises it together with
`LOGILLO_SHIPPING_VERSION`, `readme.txt`'s `Stable tag` and its changelog.

## Test

```sh
make test   # units, parcels, collection dates, rate selection — no WordPress
make lint
```

End to end, in a WordPress with WooCommerce and the plugin active, against
`dev/mock-api.php`, a stand-in for the Logillo API:

```sh
php -S 0.0.0.0:9099 dev/mock-api.php   # where WordPress can reach it
wp eval-file dev/smoke.php             # LOGILLO_MOCK: the mock as WordPress sees it
```

The script prices a cart, books three orders, reads statuses and the label,
and removes what it made. A booking on Logillo's API is a real transport
order: tests book only on the mock.
