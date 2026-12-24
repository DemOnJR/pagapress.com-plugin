=== Paga – Checkout, Cart Recovery & Order Bumps for WooCommerce ===
Contributors: pbdaemon
Donate link: https://github.com/sponsors/DemOnJR
Tags: woocommerce, checkout, abandoned cart, order bump, side cart
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.1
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
* Selling downloads? Ask for name, email and country, and leave out the address.
* Address autocomplete that needs no API key (OpenStreetMap via Photon), or Google Places with your own key. House and flat numbers are kept, and a missing house number gets a hint.
* Trust badges, a guarantee text, a coupon toggle, and one place to reword the texts shoppers see most.

= Grow the order =
* Order bumps with rules, on the classic checkout, the Checkout block and the side cart. Shoppers can choose a size or colour inside the offer. The list says whether each one shows in your shop, and if not, why.
* Side cart with a rewards bar (free shipping as your shipping zones give it or from your own amount, a discount or a free gift), product suggestions, and a cart icon for your header with the [paga_cart] shortcode.
* Fast checkout inside the side cart, a "Buy now" button and an option to skip the cart page.
* After-purchase offer on the thank-you page, plus a next-order coupon.
* Promotions: buy X get Y, quantity tiers, cart discounts, free shipping, free gifts and role pricing, with stacking rules and limits such as "the first 100 orders" or "once per customer". "You saved" is shown in the cart, checkout and emails, orders name the promotions they used, and taxes are calculated correctly.
* Promo links that apply a discount automatically, and an optional exit-intent coupon popup.

= Win back abandoned carts =
* Captures carts on the classic checkout, the Checkout block and from any add-to-cart button.
* Up to 5 reminder emails, written in the normal WordPress editor, each with an optional unique coupon that is single-use, locked to the shopper's email and set to expire.
* Never emails someone who already ordered: the shopper's orders are checked again right before every send.
* Says what happened to every cart, whether emails go out, and what the last problem was. You can also copy a recovery link and send it yourself.
* Shoppers decide: a notice with a "Don't save my cart" link, or a consent checkbox. A bot and spam filter and a "did you mean gmail.com?" typo hint keep the list clean.
* A payment that did not go through: one email with a link to pay for the same order.
* Recovery links restore the exact cart. A control group shows how many sales the emails really add.
* Optional SMS (Twilio) and signed webhooks (Zapier, Make, n8n).

= Delivery, affiliates and insights =
* Delivery dates and time slots with a capacity per slot, cutoffs, holidays and slot fees, extra preparation days for slow products, plus pickup scheduling. Shoppers read why the first date is late. If you like, customers get a reminder and can move their own date. Off by default.
* Affiliates: referral links and coupons, commission rules per affiliate, product or category, refund reversal, payouts and an affiliate dashboard. Test a link yourself, and see why an order was credited to nobody. Off by default.
* Reports based on real orders: conversion rate, order bump, after-purchase offer and recovered revenue.
* Checkout protection against card testing: a limit on order attempts per visitor, a lock after repeated failed payments, WooCommerce's Store API rate limiting switched on, and an optional strict check that refuses orders posted straight to the checkout endpoints. An email tells you when many orders are refused.
* Block a customer from their order, or let in a visitor who was locked out by mistake.
* Express pay safety: Apple Pay and Google Pay orders are not refused because of a required custom field. The customer is asked for the answer on the order confirmation page.
* Withdrawal button for shops that sell to consumers in the EU: a link on orders and at the bottom of every page, a short form that also works for guests, a confirmation by email with date and time, and a list for you. Off by default.
* Save all Paga settings to a file and load them into another shop, for example from a test shop to the live one. You see what is in the file first, and can undo it afterwards.
* Diagnostics: known conflicts with your plugins, a report for support, a link that opens the checkout without Paga (`?pagapress_bypass=1`), and a list of everything that runs on your checkout.

= In your language =
* The texts you type can be translated with WPML and Polylang. Shoppers read them in the language of the page, and reminders in the language they shopped in.
* Right-to-left shops get a mirrored checkout and side cart.

Paga has no licence key, no paid tiers and no kill switch. Nothing phones home.

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for "Paga", then install and activate it. WooCommerce must be active.
2. Open **Paga → Modules** and choose the features you want.
3. Open each module's tab to adjust it. Most settings screens start with a line that says whether the tool works, and what is missing if it does not.
4. Optional: if your store gets a lot of traffic, set a real server cron job for WordPress so recovery emails are sent on time. **Paga → Cart recovery → Health** shows how.

== Frequently Asked Questions ==

= Does it replace the WooCommerce checkout? =
No. Paga restyles and extends WooCommerce's own checkout and keeps every standard hook, so payment gateways and other checkout plugins keep working. Add `?pagapress_bypass=1` to the checkout URL (as an administrator) to see the stock checkout at any time.

= Does it work with the Checkout block? =
Yes. Designs, the distraction-free page, order bumps, the side cart, address autocomplete, cart recovery, delivery slots, promotions, the thank-you page and analytics all work on the Checkout block. The multi-step layout needs the classic checkout. Your own fields that show only when a condition is met work on the block from WooCommerce 9.9. The Modules screen shows what each feature supports.

= Is it compatible with HPOS? =
Yes. Paga declares compatibility with WooCommerce's High-Performance Order Storage and the Cart and Checkout blocks.

= Will it slow down my store? =
Scripts load only on the pages that need them, use plain JavaScript and make no extra calls to your payment gateways. Data is kept in indexed tables and purged on a schedule.

= Does it work with page caching? =
Yes. Checkout and cart pages are never cached. On cached pages, Paga refreshes its security token automatically, and affiliate visits are recorded through an uncached request.

= Does it work with a currency switcher? =
Percentages are right in every currency. Amounts you type, such as a fixed discount or a delivery fee, are in the main currency of your shop and are not converted. Paga warns you when a known switcher is active and names the places where you use an amount.

= Can I change a text that Paga shows? =
Yes. **Paga → Checkout design → Texts** has the texts shoppers see most. An empty box keeps the standard text and its translation. With WPML or Polylang, the texts you type appear in their string translation.

= I used PagaPress before. How do I move to Paga? =
PagaPress is the earlier name of this plugin. Install and activate Paga, then deactivate the PagaPress copy and delete it. Settings, orders, statistics and carts are shared, so nothing has to be set up again. While both are active, Paga stays idle and shows a reminder on the Plugins screen. Deleting the old copy keeps your data unless "Also erase everything when the plugin is deleted" is ticked under Diagnostics.

= Where are translations? =
`languages/paga.pot` is the template. Translations from translate.wordpress.org load automatically.

== External services ==

Paga works without any external service. The features below contact third parties only as described here.

= Photon address search (komoot / OpenStreetMap) =
Used by the **Address autocomplete** module, which is off until you switch it on, when its provider is set to "OpenStreetMap via Photon" (the module's default provider). When a shopper types at least 3 characters into the street address field, your server sends the typed text, the selected country and the store language to the Photon server, with your site's address in the User-Agent header as Photon's usage policy asks, and returns the suggestions. The request is proxied and cached by your site, so the shopper's IP address is not sent. Nothing is sent until the shopper types into that field. You can switch the module off, choose Google instead, or enter your own Photon server.
Service: https://photon.komoot.io/ (run by komoot GmbH, using OpenStreetMap data, © OpenStreetMap contributors, ODbL). Terms and privacy: https://www.komoot.com/terms-of-service and https://www.komoot.com/privacy. OpenStreetMap copyright: https://www.openstreetmap.org/copyright

= Google Places API (New) =
Used only if you choose "Google Places" as the address provider and enter your own API key. The shopper's browser sends the typed address text, a session token and your key directly to Google to get suggestions and the selected place's address. The "Test key" button in the settings sends one sample search from your own browser, only when you click it.
Terms: https://cloud.google.com/maps-platform/terms. Privacy: https://policies.google.com/privacy

= Twilio (SMS) =
Used only if you enable the SMS channel in **Cart recovery** and enter your Twilio credentials. For carts whose shopper ticked the SMS consent box, your server sends the phone number and the reminder text to Twilio. If you enter your shop's address in Twilio, Twilio tells your shop when somebody answers STOP or START.
Terms: https://www.twilio.com/en-us/legal/tos. Privacy: https://www.twilio.com/en-us/legal/privacy

= Webhooks (URLs you configure) =
Used only if you add webhook URLs in **Cart recovery**. Your server sends cart events (abandoned, recovered, lost, message sent) to those URLs, including the cart contents, totals, the shopper's email and phone number if given, and your site's address in the User-Agent header, signed with HMAC-SHA256. The receiving service is chosen and controlled by you, for example Zapier, Make or n8n.

= Google Analytics 4 (data layer only) =
Off by default. If you switch on "Send checkout and purchase events to Google Tag Manager (GA4)" in **Reports**, Paga adds checkout and purchase events (products, prices, order total, currency, order number) to the page's `window.dataLayer`. Paga does not load any Google script and sends nothing itself: the events reach Google only if your site already runs Google Tag Manager or the Google tag. Terms: https://marketingplatform.google.com/about/analytics/terms/us/. Privacy: https://policies.google.com/privacy

= DNS lookups =
* If you enable "Check that the email domain can receive mail" (off by default), your server does a DNS MX lookup of the domain part of the shopper's email address through its own DNS resolver.
* The **Cart recovery → Health** panel looks up your store's "From" domain (SPF/DMARC records) when an administrator opens it.

== Screenshots ==

1. Multi-step checkout with an order bump.
2. Side cart with the rewards bar and product suggestions.
3. Cart recovery: every cart, and what happened to it.
4. Cart recovery: the reminder emails.
5. Promotions: a quantity discount.
6. Reports: checkout views, orders, and what each tool added.
7. Delivery date and time at checkout.
8. Order bump editor.

== Changelog ==

= 1.8.1 =
Corrects faults in loading settings, the withdrawal form, the checkout, promotions and shops with several currencies.

* Fix: loading settings into another shop. Checkout fields that depend on a product now follow that product. Thank-you texts, checkout fields and cart recovery that were only for something missing in the other shop arrive hidden or switched off, instead of applying to everyone.
* Fix: loading your own older file keeps products whose web address changed, and Undo no longer leaves a renamed promotion twice.
* New: customers can withdraw from part of a quantity, for example one of three. The others can still be withdrawn later.
* Fix: withdrawals. Two order lines with the same name count separately, excluded products are recognised in every language, your emails come in the language of your shop, and guests behind a proxy no longer share one limit.
* New: Paga tells you when WooCommerce's own withdrawal form is on as well.
* Fix: an order was refused for a required field the shopper could not see, when the field depended on the delivery country.
* Fix: billing and shipping fields keep their own labels and rules after a change of country, and a follow-up question disappears together with the question before it.
* Fix: number fields keep zeros at the start.
* Fix: side cart. Emptying the quantity box no longer removes the product, a half-typed coupon code stays, and free gifts are not repeated on subscription renewals.
* Fix: "Buy now" on a product that just sold out no longer empties the cart.
* Fix: address suggestions no longer open after the shopper has moved on, and an address service that is down no longer slows the shop.
* Fix: a coupon from a link or the welcome popup is kept until the cart qualifies for it.
* New: free or cheaper shipping can be limited to a single shipping rate.
* Fix: a new limit on a promotion counts only orders placed after you set it.
* Fix: prices for one customer group are no longer shown to everyone, and customers who ordered as a guest no longer get the first-order discount again.
* Fix: several currencies. Cart discounts and "Buy X, get Y" are right in every currency, and reports no longer add different currencies together.
* Improved: the list of after-purchase offers says why an offer is not shown, and priority fields say that the highest number comes first.
* Fix: after-purchase offers announce shipping with its tax, and an order whose cancellation is undone gets a new next-order coupon.

= 1.8.0 =
Two new tools: the EU withdrawal button, and saving and loading your settings.

* New: withdrawal button. Since 19 June 2026, shops that sell to consumers in the EU have to let them withdraw from a contract online. Paga adds a link on orders, in order emails and at the bottom of every page, a form in two steps that also works for guests, and a confirmation by email with date and time. Off by default: switch it on under Paga > Modules.
* New: Paga > Withdrawals lists what came in and what is still to do. Orders and payments are never changed by themselves.
* New: Paga > Diagnostics > Save & load settings puts everything you set up into one file. Load it into another shop, for example from a test shop to the live one. Products are recognised by SKU or web address, and a promotion or offer whose product is missing arrives switched off.
* New: undo for a loaded file. Passwords, keys, orders, carts and affiliates are never in the file.

= 1.7.2 =
Corrections to payouts, reminders, orders and protection. No new settings.

* Affiliates: a refund or cancellation takes the commission back even while the tool is off or safe mode is on, and is checked again before a commission is approved or paid.
* Affiliates: suspended affiliates are left out of payout lists, unless you tick them in. Each currency gets its own list and is never added to another.
* Affiliates: commissions that have to wait no longer keep others from being approved.
* Cart recovery: unsubscribe links also work while the tool is off.
* Cart recovery: a reminder that is more than two days late is not sent any more, for example after the tool was off. Who ordered in the meantime gets none.
* Cart recovery: a shopper with carts on two devices gets one series of emails, for the newest cart.
* Cart recovery: new shopping after "Not recovered" starts a new cart with its own reminders.
* Delivery dates: with the pickup places of the Checkout block, an order is booked at the place the customer chose.
* Delivery dates: who comes back from a payment page can still choose their own time slot. The Checkout block's dates take less time on every page.
* "Buy these items again" leaves out free gifts, and the after-purchase offer adds no tax for buyers who are exempt.
* A second try after a failed payment no longer keeps removed answers or "You saved" of an ended promotion on the order.
* Order bumps: free gifts and automatic discounts no longer count for the rules.
* Checkout protection: behind Cloudflare or a proxy, a made-up address no longer gets around the limits.
* Privacy: the export and erase tools of WordPress also find affiliates whose account was deleted, all of their commissions, and carts saved with only a phone number.
* Large shops: old visits and expired coupons are deleted in one night, and the Cart recovery reports count everything.

= 1.7.1 =
Correct amounts, personal data and block themes. No new settings.

* Side cart: the free shipping bar now counts percentage discounts of your own promotions, so the amount still to spend is right.
* After-purchase offers: their revenue is counted like that of order bumps, without tax and shipping and minus refunds. Earlier figures are corrected by themselves after the update.
* Affiliates: when a cancelled order is completed after all, a commission that was taken back after a payout is given back, once.
* Privacy: answers to your own checkout fields are in the personal data export of WordPress, and are erased with it.
* Order confirmation with a block theme: answers to your own checkout fields were missing.
* Invoices and packing slips of "PDF Invoices & Packing Slips" show the answers to your own fields, next to the delivery date.
* Offers: both lists say which offer shoppers see first.
* A tool that is switched off no longer runs in the background. Old personal data is still deleted on time.
* Admin: affiliate reports fit on a phone, links in the commissions list are underlined, and switches and arrows are right in right-to-left languages.

= 1.7.0 =
Everything new is off until you switch it on.

* Promotions: limit how often a promotion can be used, in total ("the first 100 orders") and per customer. The list shows how many orders used it.
* Order bumps and after-purchase offers: offer a product with options, and shoppers choose the size or colour inside the offer.
* Cart recovery: when a payment does not go through, one email brings the shopper back to the same order to pay for it. It is not sent when they paid or ordered again.
* Cart recovery: who answers STOP to a text message gets no more texts, and START allows them again.
* Delivery dates: customers can move their own date until a number of hours you choose, in My Account or through a link in their emails. They see free dates at the same fee, and you get an email.
* Delivery dates: a reminder by email before the delivery or pickup.
* Fixed: on the classic checkout, an order bump above the payment methods was not updated when the cart changed.

= 1.6.0 =
This version makes Paga easier to use. It follows what shop owners ask for, and complain about, in reviews of checkout, side cart and cart recovery plugins.

* Settings: what you need first comes first, rarely used options are folded away, and a setting shows only when it matters. Products, categories and pages are searched by name. Most screens start with a line that says whether the feature works, and if not, why.
* New: the texts you type can be translated with WPML and Polylang, and Checkout design has a Texts tab for the texts shoppers see most.
* Side cart: free shipping can follow your shipping zones, the [paga_cart] shortcode puts a cart icon in your header, and the side cart can be left out on chosen pages. It takes over the look of your checkout, is mirrored in right-to-left shops and notices changes made in another tab.
* Checkout: shops with downloads can ask for name, email and country only. A missing house number gets a hint, the Google key can be tested, and the dark design stays readable with your own colour.
* Order bumps and after-purchase offers: the list names the first thing that keeps an offer from showing, and "See it on my store" opens the shop with a matching product in the cart. Failed orders get no after-purchase offer, and with a bank transfer the offer comes after the payment details.
* Cart recovery: a line says whether emails go out and what the last problem was, every cart has one clear status, emails are written in the normal WordPress editor, and you can copy a recovery link for one shopper. "Don't save my cart" lets shoppers say no, on both checkouts.
* Delivery dates: extra preparation days for slow products, and shoppers read why the first date is late. Export and invoice plugins can read the date.
* Promotions: orders and emails name the promotions they used. A warning names the amounts that a currency switcher does not convert.
* Checkout protection: block a customer from their order, let in a visitor who was locked out by mistake, see why an attempt was refused, and get at most one email a day when many orders are refused.
* Affiliates: "Test my link" says whether a visit is counted, an order without an affiliate says why, affiliates write how they want to be paid, rules use search boxes instead of ID numbers, and single payouts can be marked as paid.
* Reports and Diagnostics: every figure says what it means, and the technical list comes last.
* Accessibility: the side cart, both checkouts and the thank-you page pass automatic accessibility tests in all five designs.

Two things about promotions work differently now:

* A category also counts the products in the categories inside it, as WooCommerce's own coupons do.
* With "No other discount", shoppers get what is better for them: this promotion alone, or the others without it.

Fixed:

* Promotions: the cart never costs more than the prices in the shop. A discount for a category also reaches products with options, such as sizes, in the cart. A guest who ordered before sees the total without the first-order discount before paying.
* Amounts can be typed with a comma or a point on every screen. In some browsers "2,5" was saved as 25: if you type amounts with a comma, please look at them once.
* Gifts and rewards: a gift that sells out, or whose last piece the shopper is buying, leaves the cart and no longer blocks the checkout.
* Side cart: a wrong coupon and a quantity that is not in stock are explained inside the side cart. The keyboard stays in it, it works on a phone held sideways, and the cart icon shows in every theme.
* Checkout: a refused order for downloads keeps the saved address of the customer. A house number typed after a suggested street gets its space. The Dark look now also covers the fields of the Checkout block, and a dark main colour shows on it. Very long words fit on a phone.
* Order bumps: the list also says when an offer can never show because of its own rules.
* After-purchase offers: an accepted offer that is not paid yet has a "Pay for it now" button on the thank-you page.
* Delivery dates on the Checkout block follow the cart and the shipping method, and say when no day is free or no date is needed. On the classic checkout, a day that was refused leaves the list.
* Cart recovery: on the classic checkout, the consent text is under the email field again. Standard emails you did not change go out in the shopper's language, links made with the editor's link button work, and opening an email in the visual editor no longer changes it. "Send next email now" and the email popup say when something did not work, and why, and emails you cancelled are not planned again.
* Checkout protection: blocking a phone number no longer refuses other people whose number ends the same.
* Affiliates: refunds, failed payouts and orders credited a second time add up. Rules for a customer's first order work for guests, and affiliates see what you will really pay.
* Reports: a day starts at your shop's midnight, also after the clocks changed.
* Diagnostics: "Exit bypass" leaves the comparison. "Also erase everything when the plugin is deleted" removes everything Paga stored, also on orders and products.
* Admin: the Discounts menu is now called Promotions, as on the page itself, and wide tables fit on phones.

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

= 1.8.1 =
Corrects faults in loading settings into another shop, the withdrawal form, the checkout and promotions. Recommended if you sell in several currencies or loaded a settings file into another shop.

= 1.8.0 =
New: a withdrawal button for shops that sell to consumers in the EU (off by default), and all settings as a file that you can load into another shop.

= 1.7.2 =
Corrects affiliate payouts after refunds, late reminders, pickup places on the Checkout block and the limits behind Cloudflare. Suspended affiliates are now left out of payout lists unless you tick them in.

= 1.7.1 =
Correct amounts for the free shipping bar, after-purchase revenue and affiliate commissions, and your own checkout fields in personal data exports. After-purchase revenue can be lower than before: tax and shipping no longer count.

= 1.7.0 =
Limits for promotions, sizes and colours inside offers, an email after a failed payment, and customers can move their delivery date. New features are off until you switch them on.

= 1.6.0 =
Clearer settings, texts you can translate, and many fixes. A promotion for a category now includes the categories inside it: have a look at yours after the update. Your settings and data are kept.

= 1.4.0 =
PagaPress is now called Paga. Your settings and data are kept.

= 1.3.0 =
Adds a delivery calendar with a day view, pick list and CSV export, and lets you change an order's delivery date on the order screen.

= 1.2.0 =
Adds checkout protection, a reorganised admin with statistics per tool, and display rules on the Checkout block.

= 1.1.0 =
Adds delivery slots, promotions and affiliates (the new modules are off or rule-free until you configure them). Database tables are created automatically.
