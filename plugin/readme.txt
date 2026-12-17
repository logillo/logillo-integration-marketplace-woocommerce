=== Logillo Shipping for WooCommerce ===
Contributors: logillo
Tags: shipping, shipping rates, labels, tracking, courier
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 0.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live Logillo transport prices at checkout, booking from the order, carrier labels and tracking.

== Description ==

Logillo prices your parcel with the carriers on your Logillo contract and books the one your customer chose.

* **Courier:** your customers see live prices for each speed — economy, standard, express — or only the cheapest, with your markup and a free-shipping threshold; or a price you fix.
* **Parcel terminals:** one option per network at your own price. "Sync networks" adds an option to your zones for each network your Logillo contract delivers to, switched off for you to price and switch on. The customer picks the terminal from the network's full list, and checkout checks that Logillo delivers there before the order is paid.
* **Booking:** "Book with Logillo" on the order, or for many orders at once from the orders list. A courier pickup is ordered with the booking when the carrier collects on request.
* **Labels:** download the carrier's label from the order.
* **Tracking:** the order follows the carrier's status every hour, and your customer's emails carry the carrier's tracking link.

You need a Logillo account. Ask Logillo for one at https://logillo.com, then create an integration and its API key under Company → Integrations in the Logillo portal.

Prices are Logillo's, without VAT; WooCommerce adds tax as your shipping tax settings say. Deliveries within the European Union.

The plugin speaks English and Estonian: it follows the site's language.

== Installation ==

1. Upload the plugin in Plugins → Add New → Upload Plugin, and activate it.
2. In WooCommerce → Settings → Shipping → Logillo, choose your region and paste the API key; "Test connection" checks them. Check the collection address and contact phone, and save.
3. Saving the key sets up your shipping zones: each zone without one gets a "Logillo courier" option, named "Courier", at Logillo's live price; and each parcel terminal network your contract delivers to gets a "Logillo parcel terminal" option, at the default parcel terminal price. All are added switched off: in WooCommerce → Settings → Shipping, set their names, markup and prices, and switch them on. "Sync networks" under Shipping → Logillo does it again, for example after you add a zone or Logillo adds a network to your contract.
4. Give your products weights and sizes: carriers price on them.
5. Optionally, in Plugins, choose "Enable auto-updates" for Logillo Shipping: new versions then install on their own.

== Frequently Asked Questions ==

= What if the carriers answer slowly? =

Checkout waits up to 20 seconds (you can change it). A price search still running is picked up on the next checkout update. You can set a price to offer when no price arrives in time.

= The order was booked days after checkout. Which price applies? =

A quote holds for 24 hours and for the collection date it was given. When it no longer does, booking prices the order again for the next collection date, with the same service where possible, and notes the new price on the order.

= How do I get new versions? =

WordPress shows "Update available" on the Plugins screen when Logillo releases a new version; update from there, or turn on auto-updates for the plugin.

== Changelog ==

= 0.5.2 =
* A refused booking says what to do in plain words — add the customer's phone to the order, choose another terminal, contact Logillo — and gives the carrier's own reason; any other refusal ends with the code and request id to quote to Logillo. The same words show for a label, a status and the API key on the settings page.
* An order whose price Logillo no longer takes (the service switched off, the offer replaced or run out) is priced again and booked at once, instead of failing until the price ran out.
* A booking that got no answer in time says it may have been made: booking again gives the order that booking, never a second one.
* After changing region, the store reads only the new region's parcel terminals and prices.
* The settings page says to save a new key after testing it, and Sync networks waits for the save.

= 0.5.1 =
* A search for a town lists that town's parcel terminals first, before terminals on a street named after it elsewhere.

= 0.5.0 =
* The settings page follows the setup: a checklist on top shows what is done and what is left, and each step opens after the one before — the connection, then the collection address, then the shipping options.
* The collection address must be complete (company, contact person, phone, street, postcode, city, country); the country is chosen from a list. Logillo is offered at checkout and orders book only once it is.
* Sync networks runs by itself once the key and the collection address are both in, and can run only then. A check Logillo refuses shows Logillo's reason instead of "did not answer".
* Saving checks every value: one that is not valid — a phone, an email, a time, a number, a postcode — is not saved, and the field says why.

= 0.4.1 =
* Under the hood: pricing, parcel terminals and booking now come from Logillo's shared plugin library, the same as in the PrestaShop module. Nothing changes in how the plugin works.
* The message asking for the API key is in Estonian too.

= 0.4.0 =
* In Estonian: an Estonian site shows the plugin's checkout, order, email and settings texts in Estonian.
* At the checkout block, one box searches and picks the parcel terminal: typing narrows the list under it, and a click or Enter picks one.

= 0.3.1 =
* The sync also adds a courier option, "Courier" at Logillo's live price and switched off, to each shipping zone that has none.

= 0.3.0 =
* "Sync networks" (Shipping → Logillo) adds a parcel terminal option to your zones for each network your Logillo contract delivers to, at a default price you set, switched off. It shows what it added, what was there already and what your contract does not deliver. It runs by itself once, after a new API key is saved, and never changes, switches or removes an option.
* Every switched-on parcel terminal option is offered at checkout again; the daily contract check of 0.2.2 is gone. Picking a terminal Logillo cannot reach still asks the customer for another.

= 0.2.2 =
* The shop-wide settings — connection, collection, parcels — have their own tab, Shipping → Logillo, shared by the courier and parcel terminal methods. Saved settings carry over.
* A parcel terminal option is offered at checkout only in the countries where your Logillo contract delivers to its network. Logillo checks when you save the option and again daily; the option's settings show the result.

= 0.2.1 =
* Messages and setup steps name the settings tab as WooCommerce shows it: Shipping → Logillo courier.

= 0.2.0 =
* Parcel terminals: one shipping method per network at your own price; the customer picks the terminal at checkout, and the order books to it.
* Courier at a price you fix, beside Logillo's live price.
* Region and API key replace the API address; "Test connection" checks them before saving.
* Updates: WordPress offers each new version from Logillo's releases, and installs it on its own where auto-updates are on.

= 0.1.0 =
* First release: live prices at checkout, booking, labels, tracking.
