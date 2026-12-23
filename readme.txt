=== Paga – Checkout, Cart Recovery & Order Bumps for WooCommerce ===
Contributors: pbdaemon
Donate link: https://github.com/sponsors/DemOnJR
Tags: woocommerce, checkout, abandoned cart, order bump, side cart
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce checkout: one-page or multi-step, side cart, order bumps, cart recovery, promotions and delivery slots. Free, with no paid version.

== Description ==

Paga improves the WooCommerce checkout **without replacing it**. Your payment gateways, shipping plugins and tracking keep working, because Paga keeps WooCommerce's own checkout form, its submit request, every standard hook and the order-received page. It never unhooks other plugins.

It works with both the **classic checkout** (shortcode) and the **Checkout block**. Every feature is a module you can switch on or off, and turning one off never breaks your store.

= Checkout =
* 5 accessible designs (WCAG 2.2 AA), your logo and colours, and a distraction-free checkout page.
* One-page or multi-step layout, with a collapsible order summary on mobile.
* Field editor: reorder, rename, hide or add fields, and show fields only when a condition is met.
* Address autocomplete that needs no API key (OpenStreetMap via Photon), or Google Places with your own key. House and flat numbers are kept.
* Trust badges, a guarantee text and a coupon toggle.

= Grow the order =
* Order bumps with rules, on the classic checkout, the Checkout block and the side cart.
* Side cart with a rewards bar (free shipping, a discount or a free gift at spending tiers) and recommendations.
* Fast checkout inside the side cart, a "Buy now" button and an option to skip the cart page.
* Post-purchase offer on the thank-you page, plus a next-order coupon.
* Promotions: buy X get Y, quantity tiers, cart discounts, free shipping, free gifts and role pricing, with stacking rules. "You saved" is shown in the cart, checkout and emails, and taxes are calculated correctly.
* Promo links that apply a discount automatically, and an optional exit-intent coupon popup.

= Win back abandoned carts =
* Captures carts on the classic checkout, the Checkout block and from any add-to-cart button.
* Up to 5 reminder emails, each with an optional unique coupon that is single-use, locked to the shopper's email and set to expire.
* Never emails someone who already ordered: the shopper's orders are checked again right before every send.
* Bot and spam filter, a "did you mean gmail.com?" typo hint, and a consent notice or checkbox.
* Recovery links restore the exact cart. A holdout group shows how many sales the emails really add.
* Optional SMS (Twilio) and signed webhooks (Zapier, Make, n8n).

= Delivery, affiliates and insights =
* Delivery dates and time slots with a capacity per slot, cutoffs, holidays and slot fees, plus pickup scheduling. Off by default.
* Affiliates: referral links and coupons, commission rules per affiliate, product or category, hold periods, refund reversal, payouts and an affiliate dashboard. Off by default.
* Analytics based on real orders: conversion rate, order bump, upsell and recovered revenue.
* Checkout protection against card testing: a limit on order attempts per visitor, a lock after repeated failed payments, WooCommerce's Store API rate limiting switched on, and an optional strict check that refuses orders posted straight to the checkout endpoints.
* Express pay safety: Apple Pay and Google Pay orders are not refused because of a required custom field. The customer is asked for the answer on the order confirmation page.
* Diagnostics: a hook inspector that shows which plugins run on your checkout, conflict hints, a system report and a bypass link (`?pagapress_bypass=1`) that shows the stock WooCommerce checkout.

Paga has no licence key, no paid tiers and no kill switch. Nothing phones home.

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for "Paga", then install and activate it. WooCommerce must be active.
2. Open **Paga → Modules** and choose the features you want.
3. Open each module's tab to adjust it. Order bumps, post-purchase offers, promotions, recovery emails, delivery slots and affiliates each have their own screen in the Paga menu.
4. Optional: if your store gets a lot of traffic, set a real server cron job for WordPress so recovery emails are sent on time. **Paga → Cart recovery → Health** shows how.

== Frequently Asked Questions ==

= Does it replace the WooCommerce checkout? =
No. Paga restyles and extends WooCommerce's own checkout and keeps every standard hook, so payment gateways and other checkout plugins keep working. Add `?pagapress_bypass=1` to the checkout URL (as an administrator) to see the stock checkout at any time.

= Does it work with the Checkout block? =
Yes. Designs, the distraction-free page, order bumps, the side cart, address autocomplete, cart recovery, delivery slots, promotions, the thank-you page and analytics all work on the Checkout block. The multi-step layout and conditional fields need the classic checkout; the Modules screen shows which features support the block.

= Is it compatible with HPOS? =
Yes. Paga declares compatibility with WooCommerce's High-Performance Order Storage and the Cart and Checkout blocks.

= Will it slow down my store? =
Scripts load only on the pages that need them, use plain JavaScript and make no extra calls to your payment gateways. Data is kept in indexed tables and purged on a schedule.

= Does it work with page caching? =
Yes. Checkout and cart pages are never cached. On cached pages, Paga refreshes its security token automatically, and affiliate visits are recorded through an uncached request.

= I used PagaPress before. How do I move to Paga? =
PagaPress is the earlier name of this plugin. Install and activate Paga, then deactivate the PagaPress copy and delete it. Settings, orders, statistics and carts are shared, so nothing has to be set up again. While both are active, Paga stays idle and shows a reminder on the Plugins screen. Deleting the old copy keeps your data unless "Delete all data on uninstall" is switched on under Diagnostics.

= Where are translations? =
`languages/paga.pot` is the template. Translations from translate.wordpress.org load automatically.

== External services ==

Paga works without any external service. The features below contact third parties only as described here.

= Photon address search (komoot / OpenStreetMap) =
Used by the **Address autocomplete** module, which is off until you switch it on, when its provider is set to "OpenStreetMap via Photon" (the module's default provider). When a shopper types at least 3 characters into the street address field, your server sends the typed text, the selected country and the store language to the Photon server, with your site's address in the User-Agent header as Photon's usage policy asks, and returns the suggestions. The request is proxied and cached by your site, so the shopper's IP address is not sent. Nothing is sent until the shopper types into that field. You can switch the module off, choose Google instead, or enter your own Photon server.
Service: https://photon.komoot.io/ (run by komoot GmbH, using OpenStreetMap data, © OpenStreetMap contributors, ODbL). Terms and privacy: https://www.komoot.com/terms-of-service and https://www.komoot.com/privacy. OpenStreetMap copyright: https://www.openstreetmap.org/copyright

= Google Places API (New) =
Used only if you choose "Google Places" as the address provider and enter your own API key. The shopper's browser sends the typed address text, a session token and your key directly to Google to get suggestions and the selected place's address.
Terms: https://cloud.google.com/maps-platform/terms. Privacy: https://policies.google.com/privacy

= Twilio (SMS) =
Used only if you enable the SMS channel in **Cart recovery** and enter your Twilio credentials. For carts whose shopper ticked the SMS consent box, your server sends the phone number and the reminder text to Twilio.
Terms: https://www.twilio.com/en-us/legal/tos. Privacy: https://www.twilio.com/en-us/legal/privacy

= Webhooks (URLs you configure) =
Used only if you add webhook URLs in **Cart recovery**. Your server sends cart events (abandoned, recovered, lost, message sent) to those URLs, including the cart contents, totals, the shopper's email and phone number if given, and your site's address in the User-Agent header, signed with HMAC-SHA256. The receiving service is chosen and controlled by you, for example Zapier, Make or n8n.

= Google Analytics 4 (data layer only) =
Off by default. If you switch on "Push GA4 ecommerce events" in **Reports**, Paga adds checkout and purchase events (products, prices, order total, currency, order number) to the page's `window.dataLayer`. Paga does not load any Google script and sends nothing itself: the events reach Google only if your site already runs Google Tag Manager or the Google tag. Terms: https://marketingplatform.google.com/about/analytics/terms/us/. Privacy: https://policies.google.com/privacy

= DNS lookups =
* If you enable "Check that the email domain can receive mail" (off by default), your server does a DNS MX lookup of the domain part of the shopper's email address through its own DNS resolver.
* The **Cart recovery → Health** panel looks up your store's "From" domain (SPF/DMARC records) when an administrator opens it.

== Screenshots ==

1. Multi-step checkout with the Clean design and an order bump.
2. Side cart with the rewards bar and recommendations.
3. Cart recovery: abandoned carts list and the email sequence editor.
4. Promotions: rule editor with conditions and stacking.
5. Reports: conversion, bump, upsell and recovered revenue.
6. Delivery slots on the Checkout block.

== Changelog ==

= 1.5.2 =
* Order bumps: the offer shows again on the Checkout block on computers. Recent WooCommerce versions draw two order summaries, and the offer was placed in the hidden one. It also shows on checkout pages made with an early version of the block.
* Checkout block: ticking an offer or choosing a delivery date right after typing the address no longer empties the address fields.
* Themes: the checkout, the side cart and their buttons keep their size, colours and look in many more themes. If you coloured Paga's buttons with your own CSS, look at them after this update: write `--pagapress-primary: #000` instead of `background: #000`. This fixes squeezed address fields in Astra, double boxes in Astra and Blocksy, a narrow order summary in Twenty Twenty-Three, and "Place order" out of reach with WooCommerce 8.2 and a block theme. Trust badges no longer overlap "Place order".
* Phones: the step bar of the multi-step checkout fits, so the page no longer scrolls sideways.
* Side cart: the Checkout and View cart buttons no longer run past the edge in block themes, and "Buy now" lines up with "Add to cart".
* Delivery dates in the multi-step checkout: "After the address fields" puts the date picker inside the Shipping step. "Continue" asks for a required date and time, and the last step shows what was chosen, or what is still missing after a change of shipping method.
* Multi-step checkout: in block themes an error after "Place order" takes the shopper to the step with the field, as in other themes.
* Delivery dates: an order is no longer refused because the shopper never saw a date picker. When a theme or page builder leaves the picker out, the order goes through, is marked, and Delivery & pickup shows a warning. When no date is free at all, the shopper is told so.
* Checkout fields: email and country are always shown. Fields with display rules are optional on the My Account address forms. A required postcode or state is not asked for in countries without one.
* Cart recovery: with the opt-in checkbox, an address that fails the spam check is not kept without consent.
* Texts: help texts use the real screen names (the statistics are called Reports), the Webhooks help lists the headers really sent, and ready-made offer texts no longer make promises for your shop.

= 1.5.1 =
* Address autocomplete: choosing a new address clears the apartment of the previous one. An apartment typed for the new address is kept.
* Diagnostics: the checkout cache test now opens the checkout itself instead of the cart page, and also finds caches that send no cache headers.
* Safe mode can always be turned off: its notice, with a "Turn off safe mode" link, also shows when the Diagnostics module is off.

= 1.5.0 =
* New: item price promotions without conditions, such as a store-wide sale, now show on shop and product pages. Turn this off in Settings, Promotions.
* New: an order bump can show only when its product is already in the cart. "One more at half price" uses this and now appears.
* Promotions: a slow server no longer makes customers lose their discount, and prices without a discount are no longer rounded.
* Side cart: percentage rewards are right in every tax setup, also with the Promotions module off. Automatic discounts show their name and no Remove button.
* Checkout fields: changed address labels are kept when you save again.
* Checkout: the collapsible coupon field works with the theme's own layout.
* Cart recovery: an automatic discount no longer blocks the recovery coupon.
* Pickup locations: opening hours are optional and saved as shown. Adding a location no longer clears the hours of the others.
* Express pay: the marker that lets wallet orders skip required fields and dates only counts for payment methods with wallet buttons.

= 1.4.2 =
* Statistics now count paid orders only. Orders waiting for payment are added once paid; failed, cancelled and fully refunded orders are left out, and partial refunds are subtracted. This applies to reports, order bumps, recovered carts, after-purchase offers and discounts.
* Earlier figures are corrected once in the background, so your totals may go down after the update.
* Cart recovery: marking an old order as completed no longer closes the shopper's new cart, and one order is never credited to two carts.
* "Added by Paga" counts an order bump inside a recovered cart once.
* Order bumps added on a second payment attempt are counted.

= 1.4.1 =
* The fixes of version 1.3.1, for the renamed plugin.
* Moving from the PagaPress copy to Paga, or switching the plugin off and on again, restarts the cart recovery and commission jobs at once instead of up to an hour later.

= 1.4.0 =
* Renamed to Paga for the WordPress.org plugin directory (slug and text domain `paga`). Settings, orders and data carry over unchanged. The website stays at pagapress.com.
* Security and coding-standards fixes from a WordPress.org guideline review.

= 1.3.1 =
* Security: creating an account on the thank-you page links only that order. Earlier guest orders with the same email are linked after the customer sets a password through the emailed link, so nobody can see the orders of an address they do not own.
* Security: the automatic coupon of a new affiliate is always a new coupon. Before, an applicant whose name matched an existing coupon code got that coupon. If you use automatic coupons, check the coupons linked to your affiliates.
* Security: checkout protection now also covers the pay-for-order page, "Add payment method", grouped requests and checkout addresses written in capital letters. Repeated declines on the same order each count.
* Fixed: an affiliate payout batch can be marked paid after its CSV was downloaded.
* Fixed: an affiliate keeps the commission when a failed or cancelled order is paid after all, and "back to pending" restores the amount.
* Fixed: unticking the SMS box withdraws the consent, and consent no longer carries over to a new phone number.
* Fixed: unticking the cart reminder box also stops reminders that had already started.
* Fixed: many saves from one address no longer block a shopper's cart from recovery for good.
* Changed: new shops no longer show a "Free returns" badge. If you never saved the Checkout design settings and want it, tick it under Trust badges.

= 1.3.0 =
* New: Delivery & pickup calendar. A month view shows the deliveries and pickups booked on each day, with closed days and holidays marked.
* New: day view with every order of the day (time, method, customer, phone, address, items, status), a pick list that adds up the products to prepare, a print button and a CSV export for the day or the month.
* New: change, set or remove an order's delivery or pickup date and time on the order screen. Capacity follows the change, and the order note says when a slot goes over capacity.
* New: orders paid with Apple Pay, Google Pay and other express buttons are no longer refused when a delivery date is required. They are flagged on the order, on the Overview page and in a list, so you can set the date afterwards.
* Improved: the 14-day slot capacity table can be moved to earlier and later dates.

= 1.2.0 =
* New: Paga is free and open source with no paid version. A "Support" link on the Plugins screen and the Overview page leads to the project's donation page.
* New: Checkout protection module. It limits repeated payment attempts, locks out card-testing bots and can require a checkout token.
* New: grouped admin menu with a page per tool, an Overview page with alerts, and statistics for every tool (order bumps, after-purchase offers, promotions, cart recovery, affiliates).
* New: ready-made templates and a live preview for order bumps, recovery emails and promotions.
* New: custom checkout fields follow their display rules, order, placeholder and default value on the Checkout block (WooCommerce 9.9+).
* New: orders paid with Apple Pay, Google Pay and other express buttons are no longer blocked by required custom fields. The buyer is asked for the answers on the confirmation page.
* Fixed: 12 bugs found in the December 2026 review.

= 1.1.0 =
* New: Delivery and pickup slots module with capacity, cutoffs, holidays and slot fees.
* New: Promotions module (buy X get Y, quantity tiers, cart discounts, free shipping, gifts, promo links, exit-intent coupon). Discounts are tax-correct, and the side-cart reward discount is now a coupon line instead of a negative fee.
* New: Affiliates module (referral links and coupons, commission rules, hold periods, refund reversal, payouts, affiliate dashboard).
* New: Fast checkout in the side cart, Buy now, skip cart page, next-order coupon and rule-based thank-you content.
* Improved: recovery emails include a plain-text part; email coupons are applied by the recovery link; security tokens on cached pages refresh themselves.
* Fixed: a shopper who typed a test or disposable email no longer loses cart recovery for the session.
* Fixed: notice contrast on the Dark design.

= 1.0.0 =
* First release: checkout designs and layouts, field editor, address autocomplete, order bumps, side cart, post-purchase offers, cart recovery, analytics and diagnostics.

== Upgrade Notice ==

= 1.4.0 =
PagaPress is now called Paga. Your settings and data are kept.

= 1.3.0 =
Adds a delivery calendar with a day view, pick list and CSV export, and lets you change an order's delivery date on the order screen.

= 1.2.0 =
Adds checkout protection, a reorganised admin with statistics per tool, and display rules on the Checkout block.

= 1.1.0 =
Adds delivery slots, promotions and affiliates (the new modules are off or rule-free until you configure them). Database tables are created automatically.
