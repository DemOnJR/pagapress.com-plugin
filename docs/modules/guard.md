# Checkout protection (`guard`)

Stops card testing: bots that try stolen card numbers on your checkout, usually by posting straight to the checkout endpoints. Each attempt can cost you a gateway fee and hurts your standing with the payment provider.

## For store owners

**Paga → Checkout protection → Activity** shows what is protected now, what was refused in the last 7, 30 or 90 days, the latest 50 refused requests and the blocked customers. "Refused" means the order was stopped before it was made and before any payment. Visitor addresses are shortened (`203.0.113.x`), so the log does not identify a person.

| Protection | Default | What it does |
|---|---|---|
| Order attempts per visitor | 12 in 10 minutes | Counts every press of "Place order" on the classic checkout, the Checkout block and express buttons, every payment on the pay-for-order page and every "Add payment method". Further attempts get "Too many attempts. Please wait N minutes". |
| Lock after failed payments | 5 failed in 30 minutes → locked for 60 minutes | Counts orders that end as "Failed", and each further decline on such an order (counted when the next card is tried). While locked, the visitor cannot place orders or add a payment method. The lock ends by itself. |
| Email me when many orders are refused | On | From 20 refused attempts in a day, one email a day to the site's admin address. |
| Limit how fast one visitor can use the cart and checkout | On | Switches on WooCommerce's own Store API rate limit (WooCommerce ships it off). |
| Only accept orders from a browser that opened a shop page | Off | The strict check: order requests must carry a token that only a loaded shop page has. Leave it off if a mobile app or headless storefront places orders through the Store API. |

**Let this visitor in.** A button on each refused request (attempt limit or lock) clears that visitor's counters and lock at once. Requests refused by the strict check or because the customer is blocked have no button, as clearing counters would not change them; neither do rows logged before version 1.6.0.

**Block this customer.** A box on the order screen stores that order's billing email and phone on a list. New orders with the same email (case ignored; for Gmail also dots and `+tag`) or the same phone (digits only, with or without country code, at least 8 digits) are refused on the classic checkout, the Checkout block and the pay-for-order page with "We cannot take this order online. Please contact us." Unblock in the same box, or "Remove" under "Blocked customers". Staff who can manage the shop are never blocked, nor are the addresses that are never limited. Express buttons (Apple Pay, Google Pay, PayPal) are run by the payment plugin and may take a payment before Paga sees the email address; orders made by other routes (the admin, the WooCommerce REST API, a plugin's own order creation) are not checked.

**Personal data.** The list stays on your site. WordPress's "Export personal data" includes it; "Erase personal data" keeps the entry, to stop further orders, and says so. It is deleted with the plugin when "Also erase everything when the plugin is deleted" is ticked under Diagnostics. Turning the module off stops the blocking but keeps the list.

**Who is counted.** A visitor is the address that connects to your server (an IPv6 visitor is their /64 network). If your site is behind Cloudflare or another proxy, tick "My site is behind a CDN or proxy"; otherwise every visitor looks like the proxy (the status line warns when it sees this). Do not tick it without a proxy: bots could then fake the forwarding header.

Behind a proxy, the visitor is the last address in `X-Forwarded-For` that is not one of your proxies: whatever a visitor adds themself stands before it. Private addresses and Cloudflare are known. If two public proxies stand one after the other, name the inner one with the filter `pagapress_guard_trusted_proxies`, or all visitors count as one.

**Never limited:** logged-in shop managers, and the addresses you list under "Addresses that are never limited".

The Overview page warns you when 20 or more order attempts were refused today, and the email says the same.

Limits: the lock counts orders that reach the "Failed" status, which is what Stripe, WooPayments and most card gateways set on a decline. A gateway that only shows an error and leaves the order "Pending" is covered by the attempt limit instead. The strict token is the same for every visitor and changes weekly, so it stops direct posts, not a bot that loads your page first.

## For developers

- Pure classes (unit-tested): `Limiter` (attempt window, failure lock, `bucket()`, `mask()`, `allowed()`), `Token` (`make()`, `valid()`; 7-day period, current and previous accepted), `Log` (daily counts kept 90 days, 50 latest events; reasons `rate`, `locked`, `token`, `customer`, `lock`; each new row carries the hashed visitor key), `Blocklist` (`email_key()`, `same_phone()`, `matches()`), `Alert::due()`. `OrderBox` (order box and admin-post actions), `Privacy` (exporter, eraser, policy text; registered even with the module off).
- State: one transient per visitor, `pagapress_guard_{hmac of the address bucket}`; no address is stored with the counters. Log: option `pagapress_guard_log`; blocked customers: `pagapress_guard_blocked`; day of the last email: `pagapress_guard_mailed` (none autoloaded). The email is queued as the Action Scheduler job `pagapress_guard_alert`. Order meta `_pagapress_guard_who` links a later "Failed" status to the visitor who placed or last tried to pay the order. `_pagapress_guard_retry` marks an order that was tried again while "Failed": WooCommerce reports no status change for the next decline.
- Hooks used: `woocommerce_checkout_process` (throws, so WooCommerce shows the message), `rest_request_before_callbacks` for `POST /wc/store/v1/checkout[/id]` (any letter case, each request of a batch; HTTP 429, code `pagapress_guard_blocked`), `woocommerce_before_pay_action`, `woocommerce_after_checkout_validation` and `woocommerce_store_api_checkout_order_processed` (blocked customers; the Store API request is checked first, HTTP 403, before an order is changed), `woocommerce_add_payment_method_form_is_valid`, `woocommerce_order_status_failed`, `woocommerce_store_api_rate_limit_options`.
- Strict check: `assets/js/guard/token.js` adds the header `X-PagaPress-Guard` to this shop's own `wc-ajax` and `/wc/store/` requests (XMLHttpRequest and `fetch`); the classic checkout and pay-for-order forms also carry the hidden field `pagapress_guard`.

| Hook | Type | Args | Purpose |
|---|---|---|---|
| `pagapress_guard_skip` | filter | `bool $skip, string $where` | Exempt a request (`checkout`, `store_api`, `pay_page`, `payment_method`), for example a trusted headless client. |
| `pagapress_guard_trusted_proxies` | filter | `string[] $proxies` | Addresses or ranges of your own public proxies besides Cloudflare. |
| `pagapress_guard_blocked` | action | `string $reason, string $where` | A request was refused (`rate`, `locked`, `token`, `customer`) or a lock started (`lock`). |
