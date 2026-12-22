# Promotions (`promotions`)

Automatic, code-less discounts with a deterministic rule engine, promo links, "You saved" everywhere and an optional welcome-coupon popup. Discounts use only core WooCommerce mechanisms (line prices, coupon lines, shipping rates, zero-price gift lines). **Never negative fees**, so VAT is correct for prices entered with or without tax and for mixed rates.

## For store owners

Create rules on **Paga → Discounts** (`pagapress-promotions`). The list shows each promotion's kind, status, schedule, orders, discount given and order totals (the full value of orders that used it, not extra revenue it caused); those figures count paid orders only. While one promotion is edited the figures and the list are hidden and **All promotions** goes back. The editor asks, in this order: the offer (name shoppers see, what it does), the discount, on which products (searched by name), when, for whom, how it looks, and under **More options** your own name for it, its place in the order, how it combines, the most it can take off and subscription products.

**Paga → Discounts → Settings**: a status line (how many promotions are running), how two promotions on one product combine, what shoppers see (You saved, crossed-out prices, shop prices), and the folded sections Limits, Promotion links, Welcome popup and For testing.

### Rule types and phases

Phases always run in this order, each seeing the result of the previous one:

| Phase | Type | What it does | Applied as |
|---|---|---|---|
| 1 item | Item price | % off, amount off or fixed price per unit (sales, role pricing, scheduled sales) | cart line price |
| 2 tiers | Quantity tiers | `bulk` (all units get the highest tier reached) or `tiered` (each band its own price); counted per line, per product or across the matching set; optional volume table on the product page | cart line price |
| 3 bogo | Buy X get Y | same products (cheapest units rewarded) or other products/categories; free, % off or amount off; max applications | virtual coupon (per-line amounts) |
| 4 cart | Cart discount | % or fixed off the subtotal after phases 1–3 (or off matching items) | virtual coupon |
| 5 shipping | Shipping | free or % off, optionally only some methods (local pickup excluded by default) | `woocommerce_package_rates` |
| 6 gift | Free gift | adds a product at price 0, quantity locked, removed when the rule stops applying | zero-price line (`pagapress_promo_gift`) |

**Priority** (lower first, tie → id) orders rules inside a phase. **Stacking**: *stackable* (default), *exclusive in its phase* (lower-priority rules of the phase are skipped when it applies), *exclusive* (all other rules except shipping and gifts are skipped when it gives a discount). When several item/tier rules match a line, **the best price for the customer wins** (setting: or first by priority, or compound). BOGO units are rewarded once across all BOGO rules.

**Guards, applied last**: per-rule *maximum discount*, optional per-order maximum (% of subtotal), and a *margin floor* (minimum % of the original price per line, never below 0). Coupon amounts are taken back first, then item adjustments.

**Products this rule applies to**: include products/categories, exclude products/categories, exclude items on sale, exclude subscription products (default on).

**Conditions** (groups OR-ed, conditions inside a group AND-ed, cheap checks first): cart subtotal, item count, cart contains products/categories, customer role (incl. "guest"), logged in, first order, previous order count, total spent (HPOS-safe, cached 12 h per customer, busted on order status changes), billing country, coupon applied / not applied, arrived via promo link.

**Schedule**: start/end date-time, weekdays and daily hours, all in the store timezone (overnight windows such as 22:00–02:00 belong to the day they start). Optional badge text and countdown on product pages/shop for item, tier and BOGO rules.

**Manual coupons**: while a manual *individual-use* coupon is applied, BOGO and cart rules are skipped unless "Also apply with individual-use coupons" is ticked; item prices still apply. Use the "Coupon" condition for anything finer.

### Templates

"Add promotion" and the empty list both offer ready-made promotions: spend 50 save 10%, free shipping over 50, 10% off the first order, buy more save more (quantity tiers), buy 2 get 1 free, a store-wide sale and 5% for returning customers. A template opens the editor filled in; amounts are examples to adjust. Nothing is saved until you press Save. Developers: `RuleSchema::templates()` returns complete, normalized rules.

### How discounts appear

- Coupon-phase rules become one Paga-managed **virtual coupon per promotion** (`pagapress-promo-{id}`, no coupon post), labelled with the rule label. They are added/removed automatically, cannot be typed by customers, and have no remove link in the classic cart/checkout. If a customer removes one anyway (Cart/Checkout block chip), it stays removed for the rest of their session. Gifts removed in the block cart are not re-added that session either.
- **Shop and product pages** show item price promotions without conditions (a store-wide sale, for example) as a crossed-out price and the new price, also for variations and in the data search engines read (setting). Promotions with conditions show from the cart on, because they depend on the cart or the customer. Grouped products keep their own price text. With a page cache, clear it when a promotion starts or ends.
- **"You saved $X"** (rule savings + regular sale savings, setting): classic cart and checkout, side cart, Cart/Checkout blocks (order-meta slot), thank-you page, My Account and emails (`woocommerce_get_order_item_totals`). On orders (confirmation, My Account, emails) a **Promotions** row under it names the promotions that took something off, from what is saved on the order: names only, no amounts. The admin order screen names them too.
- **Strikethrough**: native in the blocks; classic cart and side cart via `woocommerce_cart_item_price`; order lines show the original subtotal struck through.
- Shop managers can enable a "Why this price?" trace in the classic cart/checkout; every order has a **Promotions** meta box with applied rules, amounts and why others were skipped.

### Promo links

`https://shop.example/any-page/?pagapress_promo=CODE` — CODE is either a promotion code (a rule with the condition *Arrived via promo link* = CODE) or a normal WooCommerce coupon. The visitor gets a WooCommerce session cookie, the code is stored in the session (coupons are applied as soon as the cart has items, including Store API add-to-cart), and they are redirected (302, no-cache) to the same URL without the parameter. Optional short links `/go/CODE/` (prefix configurable, `?to=/page/` to choose the landing page; no rewrite rules needed).

**Page caches**: the link response is always a redirect, which WP Super Cache (and other caches) never store, so every visit to a link reaches PHP. Note: WP Super Cache *does* cache other query-string URLs unless "Don't cache pages with GET parameters" is on (this dev stack: `$wp_cache_no_cache_for_get = 0`); in mod_rewrite mode its rules require an empty query string. Because the landing page itself may be served from cache (where WooCommerce notices are not printed), the notice is also passed in a 2-minute `pagapress_promo_notice` cookie and shown once as an accessible toast by `assets/js/promotions/front.js`.

### Welcome / exit-intent popup (off by default)

Accessible dialog (focus trap, Esc, labelled fields, honeypot) shown on exit intent (desktop; after the delay on touch devices) and/or after a delay on the first visit, at most once every N days (localStorage) and never again once claimed; guests only and not on the checkout by default. The email is checked with the cart-recovery **BotShield** (and its consent mode: notice / required checkbox / none). The coupon is created by the recovery module's `Coupons::create()` and shaped through its public `pagapress_recovery_coupon` filter (only while the popup is issuing): unique, single use, locked to the email, expiring, with its own type/amount/minimum spend; recovery's daily cleanup deletes it when expired and unused. One code per email (an unused code is reissued). The coupon is applied to the cart immediately (or as soon as it has items), the billing email is pre-filled, and the email is handed to cart recovery when recovery is enabled.

### Side cart rewards bar

When this module is active, the rewards bar's percent/fixed tiers become the virtual coupon `pagapress-sidecart-reward` ("Reward: …") instead of a negative fee. Without the module the old fee is used. The "after discounts" basis does not count the reward's own coupon.

## Performance and safety

- Rules are compiled on save (sorted, ID maps, cheap-first conditions) into one non-autoloaded option + object cache; evaluating a cart needs no query once warm (customer history only when a rule uses it, then cached).
- One evaluation per totals pass, memoized by cart/customer/currency signature within the request. Item prices are always recomputed from the original price kept in cart item data (`pagapress_promo_orig`), so repeated `calculate_totals()` calls never compound.
- **Safety valve**: if evaluation throws, no promotions are applied for that pass (original prices, no rule coupons), the error is logged (Diagnostics debug log, or the WC logger `pagapress` for errors) and a notice is shown on Paga admin screens for a day. Every hook is wrapped so the Store API never fatals. A slow evaluation (over 50 ms, `pagapress_promotions_budget_ms`) is only logged: customers keep their discount.
- Multi-currency: percentages are always right. Fixed amounts, fixed prices and spending goals are in the shop's currency; return the rate from `pagapress_promotions_currency_rate` to have Paga multiply them (only for switchers that do not convert the price Paga sets afterwards, or it converts twice). When a known switcher is active and the shop uses an amount somewhere (a promotion, a side cart goal, an order bump, an after-purchase offer or a fee for a delivery time), the Overview and Diagnostics say where; Promotions says it when a promotion does. Promotions and goals are left out while something uses that filter (`CurrencySwitchers`; the filter `pagapress_currency_switchers` changes the list of switchers found).

## Data

- Option `pagapress_promotions_rules` (source), `pagapress_promotions_compiled` (compiled), both not autoloaded.
- Table `{prefix}pagapress_promo_usage` (rule_id, order_id, discount, order_total, currency; unique order+rule). A row exists only while the order counts: it is added once the order is paid and removed when it is cancelled, failed or fully refunded.
- Order meta `_pagapress_promotions` (saved total and breakdown, applied rules with amounts, API coupons, promo-link codes, compact trace) and `_pagapress_promotions_tracked`. Line meta `_pagapress_orig_price`, `_pagapress_rule_ids`, `_pagapress_line_saving`, `_pagapress_promo_gift`, `_pagapress_promo_coupons` (per-line rule-coupon amounts, so an admin order recalculation keeps them).
- Event `promo_applied` (server-side, once per order and counted only once it is paid, one per rule: `object_id` = rule id, `value` = discount; API coupons with `object_id` 0 and `code`). The popup fires `email_captured` with `source=promo_popup`.
- Session keys: `pagapress_promo_codes`, `pagapress_promo_virtual`, `pagapress_promo_entries`, `pagapress_promo_dismissed`, `pagapress_promo_gifts_dismissed`, `pagapress_promo_state`, `pagapress_promo_pending_coupons`, `pagapress_promo_popup_code`.
- Store API: cart extension `pagapress-promotions` → `saved`, `saved_formatted`, `label`, `show`, `coupon_labels`, `free_shipping`, `applied[]`.

## Developer API

```php
// Register a discount for the current totals pass (call on every pass while it applies, e.g. on
// woocommerce_cart_calculate_fees). Returns false when promotions are unavailable → use your fallback.
\PagaPress\Modules\Promotions\Api::virtual_discount( 'my-id', 'Loyalty: 5 off', 5.0, 'fixed' ); // or 'percent'
```

Pure classes (no WordPress): `RuleSchema` (normalize/validate/compile), `Conditions`, `Schedule`, `CartContext`, `Engine`. Tests: `tests/unit/Promotions*Test.php`.

### Filters

| Filter | Args | Purpose |
|---|---|---|
| `pagapress_promotions_rules` | `$rules` | Add/alter rules before compiling (code-defined rules need an `id`). |
| `pagapress_promotions_context` | `$data, $cart` | Engine input array before `CartContext::from_array()`. |
| `pagapress_promotions_engine_options` | `$opts` | `line_strategy`, `floor_percent`, `max_order_percent`. |
| `pagapress_promotions_result` | `$result, $ctx, $cart` | Engine output before it is applied. |
| `pagapress_promotions_budget_ms` | `$ms` | Evaluations slower than this are logged (default 50). |
| `pagapress_promotions_currency_rate` | `$rate, $currency` | Multiplier for fixed amounts/thresholds. |
| `pagapress_currency_switchers` | `string[] $names` | Currency switchers found on the site (empty = no warning). |
| `pagapress_promotions_customer_history` | `$history, $user_id, $email` | `order_count`, `total_spent`. |
| `pagapress_promotions_history_statuses` | `$statuses` | Order statuses counted as history. |
| `pagapress_promotions_virtual_coupons` | `$entries, $cart` | Paga virtual coupons about to be applied. |
| `pagapress_promotions_coupon_label` | `$label, $entry` | Label of a virtual coupon. |
| `pagapress_promotions_free_shipping_excluded_methods` | `$methods` | Methods never discounted (default local pickup). |
| `pagapress_promotions_savings` | `$state, $cart` | Savings summary shown everywhere. |
| `pagapress_promotions_order_meta` | `$meta, $order` | `_pagapress_promotions` before saving. |
| `pagapress_promotions_promo_link_result` | `$result, $raw` | Outcome of a promo link. |
| `pagapress_promotions_promo_link_redirect` | `$url, $raw, $result` | Where a link redirects. |
| `pagapress_promotions_popup_wanted` | `$bool, $page_type` | Show the popup on this page. |
| `pagapress_promotions_popup_coupon` | `$coupon, $email` | Popup coupon before it is saved. |

### Actions

| Action | Args |
|---|---|
| `pagapress_promotions_booted` | `$module` |
| `pagapress_promotions_rules_saved` | `$rules` |
| `pagapress_promotions_evaluated` | `$result, $ctx, $cart` |
| `pagapress_promotions_failed` | `$throwable` |
| `pagapress_promotions_coupon_dismissed` | `$code` |
| `pagapress_promotions_gift_added` | `$cart_key, $product_id, $rule_id` |
| `pagapress_promotions_promo_link` | `$result, $raw` |
| `pagapress_promotions_popup_claimed` | `$code, $email` |
| `pagapress_promotions_order_processed` | `$order, $meta` |

Front endpoint: `wc-ajax=pagapress_promo_popup` (nonce `pagapress-front`). REST (manage_woocommerce): `GET/POST pagapress/v1/promotions`, `DELETE pagapress/v1/promotions/{id}`, `GET pagapress/v1/promotions/search?q=`.

Templates (theme-overridable under `yourtheme/pagapress/promotions/`): `savings-row`, `savings-sidecart`, `trace`, `volume-table`, `badge`, `popup`.

## Known limitations (v1)

- The Cart/Checkout block coupon chip still has its "×"; removing it keeps the promotion off for the session (documented behaviour).
- Order-bump lines (`pagapress_bump_id`) and side-cart gift lines are never discounted by promotions; bump discounts are not part of the engine yet.
- No total-uses / per-customer usage limits or budget caps per rule yet (usage is recorded, so they can be added).
- Recalculating an order in the admin keeps rule-coupon amounts (saved per line); API coupons (side cart reward) recalculate as a plain fixed-cart discount.
- No built-in adapter for any currency switcher: Paga warns instead (see Performance and safety).
- WooCommerce's own incl-tax discount display can show a 1-cent rounding difference in the order "Discount" row (same as with any core coupon); totals and tax are exact.
