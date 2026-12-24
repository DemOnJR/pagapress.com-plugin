# Reports (`analytics`)

Honest checkout metrics measured from real orders, stored in your own database. Block support: full.

## For merchants

**Paga → Reports** (`pagapress-reports`; settings on its *Settings* tab; range 7 / 30 / 90 days, compared with the previous period of the same length):

- KPI cards: checkout views, orders, checkout conversion rate, average order value, order bump revenue, after-purchase revenue, recovered revenue, abandoned carts.
- Funnel: checkout viewed → shipping step → payment step → order placed (distinct sessions). Step stages only exist in the multi-step layout.
- Daily chart (inline SVG, no library) with a "Show data table" fallback.
- Top order bumps and after-purchase offers (views, accepts, accept rate, revenue).

How numbers are measured:

**Only paid orders count**, on the day they were placed. An order counts once its status is paid (processing, completed), or once it has a payment date and is not pending, failed, cancelled, refunded or in the trash. A bank transfer is added when you mark it as paid. Partial refunds are subtracted; fully refunded orders are left out. If a failed order is paid later, it comes back. The same rule applies to bumps, recovered carts, after-purchase offers and discounts.

Visits and clicks of people who can manage the shop (`manage_woocommerce`) are not recorded: views of steps and offers, side cart openings, offer accepts and removals, recovery link clicks, typed emails and affiliate visit events (`EventSanitizer::is_browsing_event()`). Their orders count like anybody's. Every figure on the screen has one line saying what it counts.

| Metric | Source |
|---|---|
| Checkout views | `checkout_view`, recorded server-side when a non-empty checkout renders, once per session per day (plus client events, de-duplicated). |
| Orders / revenue / AOV | `order_placed` on `woocommerce_checkout_order_processed` and `woocommerce_store_api_checkout_order_processed`, once per order; counted only once the order is paid, value = order total minus refunds. |
| Bump revenue | `bump_revenue` per bump, recorded at order time and counted once the order is paid, from line item meta `_pagapress_bump_id` (line total excl. tax, minus refunds). |
| After-purchase revenue | `upsell_revenue`, when a linked upsell order is paid: the products of that order, without tax and shipping, minus refunds. |
| Recovered revenue | `cart_recovered` value (Recovery module). |
| Abandoned carts | `cart_abandoned` count (Recovery module). |

Days follow the site timezone.

Settings: record browser events (default on), GA4 `dataLayer` pushes (default off), retention (default 365 days; a daily Action Scheduler job `pagapress_analytics_purge`, group `pagapress`, deletes older rows).

**GA4**: when enabled, pushes `begin_checkout` (checkout load), `add_shipping_info` (shipping method change), `add_payment_info` (payment method change or at place order) and `purchase` (thank-you page, once per order, guarded by order meta `_pagapress_ga4_purchase`) with items, each preceded by `{ecommerce: null}`. Leave it off if another plugin (e.g. GTM4WP) already sends GA4 ecommerce events.

**Privacy**: no PII is stored. Keys like email, name, phone, address, postcode, billing_* are dropped and any value that looks like an email is discarded. The Woo session id is stored only as a salted hash.

## For developers

Table `{prefix}pagapress_events`: `id, event varchar(40), session varchar(64), order_id, object_id, value decimal(19,4), meta longtext JSON, created_at datetime (GMT)`; indexes `(event, created_at)`, `order_id`, `session`.

Any module records events with `PagaPress\Events::track( $event, $props )`; the module listens on `pagapress_track`. Props `order_id`, `value`, `object_id` (fallbacks `bump_id`, `upsell_id`, `offer_id`, `product_id`) become columns, other scalars go to `meta` (max 20 keys, 190 chars).

Rules: events ending in `_view` are de-duplicated per session + object (+ `step`) per day and dropped when there is no session; `order_placed`, `bump_revenue`, `upsell_revenue`, `cart_recovered` are unique per order + object. Rows of an order that does not count are kept under the event name with the prefix `off_`, and renamed back when it does.

Front: sets `pagapressFront.modules.analytics.enabled` (core JS then persists `PagaPress.track()` calls). DOM events `pagapress:*` are emitted by core JS; GA4 pushes are also emitted as `pagapress:ga4`.

Several currencies: amounts are in the shop's own currency. An order in another one is counted, but its amount is stored as 0, because Paga does not know the exchange rate.

REST: `GET /wp-json/pagapress/v1/analytics/summary?days=7|30|90` (capability `manage_woocommerce`) returns `{days, range, currency, kpis, funnel, daily, top}`.

Code: SQL in `Repository`, math (rates, AOV, deltas, ranges, series) in `Metrics` (unit-tested), `Chart` (SVG), `Ga4` (payload builders), `EventSanitizer` (PII rules).

**Order rule**: `PagaPress\OrderStats` decides whether an order counts and its value after refunds, and runs `pagapress_order_stats( $order, $counts, $net )` whenever that may have changed. Set absolute values in listeners: it can run several times. Version 1.4.2 corrects earlier figures once with the background job `pagapress_stats_rebuild`.

### Filters
| Filter | Args | Purpose |
|---|---|---|
| `pagapress_order_counts` | `bool $counts, WC_Order` | Whether an order counts in the statistics. |
| `pagapress_analytics_event_props` | `array $props, string $event` | Change props before storing; return `false` to skip. |
| `pagapress_analytics_order_unique_events` | `string[]` | Events unique per order. |
| `pagapress_analytics_order_bumps` | `array<int,float> $bumps, WC_Order` | Bump id → revenue for an order. |
| `pagapress_analytics_summary` | `array $summary, int $days` | Dashboard/REST data. |
| `pagapress_analytics_top_limit` | `int` | Rows in the top table (default 10). |
| `pagapress_analytics_ga4_checkout` | `array $payload` | `begin_checkout` payload (others are derived from it). |
| `pagapress_analytics_ga4_purchase` | `array $payload, WC_Order` | `purchase` payload. |

### Actions
`pagapress_analytics_event_stored( $event, $row )`, `pagapress_analytics_dashboard_after( $summary )`, Action Scheduler `pagapress_analytics_purge`.

## Per-tool statistics

The events recorded here also feed each tool's own page, with one rule everywhere (`PagaPress\Admin\ToolStats`):
the last 7, 30 or 90 local days (today included, `?days=`), compared with the period of the same length just before.

- **Offers → All offers** (the Offers page's first tab): every order bump and after-purchase offer in one list with the same columns (shown, accepted, accept rate, orders, revenue added), sorted by revenue, plus a short guide to which kind of offer fits which goal.
- **Offers → Order bumps**: views, accepts, accept rate, bump revenue (cards and per-bump columns).
- **Offers → After-purchase offers**: offers shown, accepted, accept rate, paid revenue (cards and per-offer columns), and next-order coupons issued, used, use rate and the totals of orders that used one.
- **Promotions**: orders with a discount, discount given, average discount and order totals, and the same figures per promotion in the list. These come from the promotions' own usage table, so they work with Reports off too; an order that used two promotions counts once in the cards.
- **Cart recovery → Overview**: abandoned carts, recovered orders, recovery rate, recovered revenue, revenue per email, discount cost and holdout uplift, all for the carts abandoned in the range (from the recovery tables, so Reports is not needed). Below: each email's sent, clicked and recovered figures (a recovered order counts for the last email clicked), the most abandoned products, and why carts were not emailed (cart rules, holdout, and emails skipped on send).
- **Overview**: what each tool did in the last 30 days. *Added* rows (bump lines, paid after-purchase orders, recovered orders) add up to "Added by Paga", with a bump inside a recovered order counted once; *Influenced* rows (whole orders with a next-order coupon or an affiliate referral) overlap and are not added; *Cost* is discounts given.

A tool that is switched off has no repeated background jobs. Only the nightly clean-up stays for as long as there is old data to delete.

With Reports off there are no dated events: the bump list shows its all-time counters, All offers shows the list without figures, and the offer pages say how to turn Reports on.

The Overview's "Needs your attention" list comes from `pagapress_overview_alerts`: cart recovery (scheduler not running, every email switched off, failed sends in the last 7 days, no valid From address), Diagnostics (safe mode, warning-level conflicts), order bumps and after-purchase offers whose product cannot be sold, and tools that only work with the classic checkout while the page uses the Checkout block.
