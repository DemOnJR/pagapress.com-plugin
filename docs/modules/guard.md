# Checkout protection (`guard`)

Stops card testing: bots that try stolen card numbers on your checkout, usually by posting straight to the checkout endpoints. Each attempt can cost you a gateway fee and hurts your standing with the payment provider.

## For store owners

**PagaPress → Checkout protection** shows what was refused in the last 7, 30 or 90 days, the rules that are on, and the latest 50 events. Visitor addresses are shortened (`203.0.113.x`), so the log does not identify a person.

| Protection | Default | What it does |
|---|---|---|
| Order attempts per visitor | 12 in 10 minutes | Counts every press of "Place order" on the classic checkout, the Checkout block and express buttons, every payment on the pay-for-order page and every "Add payment method". Further attempts get "Too many attempts. Please wait N minutes". |
| Lock after failed payments | 5 failed in 30 minutes → locked for 60 minutes | Counts orders that end as "Failed", and each further decline on such an order (counted when the next card is tried). While locked, the visitor cannot place orders or add a payment method. The lock ends by itself. |
| Store API rate limiting | On | Switches on WooCommerce's own limit for the cart and checkout endpoints (WooCommerce ships it off). |
| Strict check | Off | Order requests must carry a token that only a loaded shop page has. Refuses scripts that post straight to the endpoints. Leave it off if a mobile app or headless storefront places orders through the Store API. |

**Who is counted.** A visitor is the address that connects to your server (an IPv6 visitor is their /64 network). If your site is behind Cloudflare or another proxy, tick "My site is behind a CDN or proxy"; otherwise every visitor looks like the proxy. Do not tick it without a proxy: bots could then fake the forwarding header.

**Never limited:** logged-in shop managers, and the addresses you list under "Addresses that are never limited".

The Overview page warns you when 20 or more order attempts were refused today.

Limits: the lock counts orders that reach the "Failed" status, which is what Stripe, WooPayments and most card gateways set on a decline. A gateway that only shows an error and leaves the order "Pending" is covered by the attempt limit instead. The strict token is the same for every visitor and changes weekly, so it stops direct posts, not a bot that loads your page first.

## For developers

- Pure classes (unit-tested): `Limiter` (attempt window, failure lock, `bucket()`, `mask()`, `allowed()`), `Token` (`make()`, `valid()`; 7-day period, current and previous accepted), `Log` (daily counts kept 90 days, 50 latest events).
- State: one transient per visitor, `pagapress_guard_{hmac of the address bucket}`; no address is stored with the counters. Log: option `pagapress_guard_log` (not autoloaded). Order meta `_pagapress_guard_who` links a later "Failed" status to the visitor who placed or last tried to pay the order. `_pagapress_guard_retry` marks an order that was tried again while "Failed": WooCommerce reports no status change for the next decline.
- Hooks used: `woocommerce_checkout_process` (throws, so WooCommerce shows the message), `rest_request_before_callbacks` for `POST /wc/store/v1/checkout[/id]` (any letter case, each request of a batch; HTTP 429, code `pagapress_guard_blocked`), `woocommerce_before_pay_action`, `woocommerce_add_payment_method_form_is_valid`, `woocommerce_order_status_failed`, `woocommerce_store_api_rate_limit_options`.
- Strict check: `assets/js/guard/token.js` adds the header `X-PagaPress-Guard` to this shop's own `wc-ajax` and `/wc/store/` requests (XMLHttpRequest and `fetch`); the classic checkout and pay-for-order forms also carry the hidden field `pagapress_guard`.

| Hook | Type | Args | Purpose |
|---|---|---|---|
| `pagapress_guard_skip` | filter | `bool $skip, string $where` | Exempt a request (`checkout`, `store_api`, `pay_page`, `payment_method`), for example a trusted headless client. |
| `pagapress_guard_blocked` | action | `string $reason, string $where` | A request was refused (`rate`, `locked`, `token`) or a lock started (`lock`). |
