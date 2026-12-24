# Promotions (`promotions`)

Automatic, code-less discounts with a deterministic rule engine, promo links, "You saved" everywhere and an optional welcome-coupon popup. Discounts use only core WooCommerce mechanisms (line prices, coupon lines, shipping rates, zero-price gift lines). **Never negative fees**, so VAT is correct for prices entered with or without tax and for mixed rates.

## For store owners

Create promotions on **Paga → Promotions** (`pagapress-promotions`). The list shows each promotion's kind, status, schedule, orders, discount given and order totals (the full value of orders that used it, not extra revenue it caused); those figures count paid orders only. While one promotion is edited the figures and the list are hidden and **All promotions** goes back. The editor asks, in this order: the offer (name shoppers see, what it does), the discount, on which products (searched by name), when, for whom, how it looks, and under **More options** your own name for it, its place in the order, how it combines, the most it can take off and subscription products.

**Paga → Promotions → Settings**: a status line (how many promotions are running), how two promotions on one product combine, what shoppers see (You saved, crossed-out prices, shop prices), and the folded sections Limits, Promotion links, Welcome popup and For testing.

### What a promotion can do

The kinds always run in this order, and each one sees the result of the one before:

| What it does | Choices | Applied as |
|---|---|---|
| Lower product prices | A percentage off, an amount off or a fixed price for each item. | cart line price |
| Buy more, pay less | *All items get the best discount reached*, or *Each group of items gets its own discount*. Counted together: the same product with the same options, the same product in all its options, or all matching products. A price table on the product page is optional. | cart line price |
| Buy X, get Y | The same products (the cheapest is discounted) or other products and categories; free, a percentage or an amount off; how many times it can count in one cart. | virtual coupon (amounts per line) |
| Discount on the cart | A percentage or an amount off what is left after the promotions above, or off the chosen products only. | virtual coupon |
| Free or cheaper shipping | Free or a percentage off, for every method except local pickup or only for those you tick. | `woocommerce_package_rates` |
| Free gift | A product at price 0. Its quantity is fixed, and it leaves the cart when the promotion no longer applies or the gift sells out. | zero-price line (`pagapress_promo_gift`) |

**On which products**: only these products or categories, not these products or categories, not products already on sale, and (More options) not subscription products, which is ticked at first. A category includes the categories inside it.

**When**: start and end, days of the week and hours of the day, all in your shop's time zone. Hours such as 22:00 to 02:00 belong to the day they start.

**For whom**: what the cart is worth, the number of items, products or categories in the cart, the customer's role (also "Guest"), signed in or not, their first order, how many orders they placed and what they spent before, the billing country, a coupon, or a promotion link. All conditions of a group must be true; with several groups, one group is enough. For guests, the email address typed at the checkout tells whether it is their first order, so the total is right before they pay.

**More options**
- *Place in the order*: promotions of the same kind run from the lowest number.
- *With other promotions*: *Combines with them* (the default), *No other promotion of the same kind* (those of its kind that come later are skipped), or *No other discount*: the shopper gets what is better for them, this promotion alone or the others without it. Free shipping and gifts still apply.
- *Most it can take off one order*: a limit for this promotion.
- *How often*: orders that can have it in total ("the first 100 orders"), and orders of one customer. Empty means no limit.
  - Orders count from the moment you set a limit; older orders never do. An order that waits for its payment counts; a cancelled or failed order gives its place back.
  - A customer is known by their account or email address, so a guest sees the full price as soon as they type an address that has used it.
  - The list shows "Used by 40 of 100 orders", and *Used up* when all are gone.
  - When the last place goes while somebody is at the checkout, their order is stopped once and they see the new total before they order.
- *Also with coupons that cannot be combined*: while a shopper uses a coupon marked "individual use only", buy X get Y and cart discounts stop unless this is ticked. Lower product prices still apply.

When two promotions fit one product, **the shopper gets the better price**. The settings can change this to "only the one with the higher place in the order counts" (then *No other discount* stops the others as soon as it takes something off) or "both count, one after the other". An item is rewarded by one buy X get Y promotion at most.

Two limits in the settings are applied last: the most Paga takes off one order, and the lowest price an item may be sold for (a share of its price, never below 0).

### Templates

"Add promotion" and the empty list both offer ready-made promotions: spend 50 save 10%, free shipping over 50, 10% off the first order, buy more save more (quantity tiers), buy 2 get 1 free, a store-wide sale and 5% for returning customers. A template opens the editor filled in; amounts are examples to adjust. Nothing is saved until you press Save. Developers: `RuleSchema::templates()` returns complete, normalized rules.

### How discounts appear

- Coupon-phase rules become one Paga-managed **virtual coupon per promotion** (`pagapress-promo-{id}`, no coupon post), labelled with the rule label. They are added/removed automatically, cannot be typed by customers, and have no remove link in the classic cart/checkout. If a customer removes one anyway (Cart/Checkout block chip), it stays removed for the rest of their session. Gifts removed in the block cart are not re-added that session either.
- **Shop and product pages** show item price promotions without conditions (a store-wide sale, for example) as a crossed-out price and the new price, also for variations and in the data search engines read (setting). Promotions with conditions show from the cart on, because they depend on the cart or the customer. Grouped products keep their own price text. With a page cache, clear it when a promotion starts or ends.
- **"You saved $X"** (rule savings + regular sale savings, setting): classic cart and checkout, side cart, Cart/Checkout blocks (order-meta slot), thank-you page, My Account and emails (`woocommerce_get_order_item_totals`). On orders (confirmation, My Account, emails) a **Promotions** row under it names the promotions that took something off, from what is saved on the order: names only, no amounts. The admin order screen names them too.
- **Strikethrough**: native in the blocks; classic cart and side cart via `woocommerce_cart_item_price`; order lines show the original subtotal struck through.
- Under *For testing*, shop managers can switch on a list in the classic cart and checkout that shows why each price is what it is; every order has a **Promotions** box with the promotions that applied, their amounts and why others were skipped.

### Promo links

`https://shop.example/any-page/?pagapress_promo=CODE` — CODE is either a promotion code (a promotion with the condition *They came from a promotion link*, *with the code* CODE) or a normal WooCommerce coupon. The visitor gets a WooCommerce session cookie, the code is stored in the session (coupons are applied as soon as the cart has items, including Store API add-to-cart), and they are redirected (302, no-cache) to the same URL without the parameter. Optional short links `/go/CODE/` (prefix configurable, `?to=/page/` to choose the landing page; no rewrite rules needed).

**Page caches**: the link response is always a redirect, which WP Super Cache (and other caches) never store, so every visit to a link reaches PHP. Note: WP Super Cache *does* cache other query-string URLs unless "Don't cache pages with GET parameters" is on (this dev stack: `$wp_cache_no_cache_for_get = 0`); in mod_rewrite mode its rules require an empty query string. Because the landing page itself may be served from cache (where WooCommerce notices are not printed), the notice is also passed in a 2-minute `pagapress_promo_notice` cookie and shown once as an accessible toast by `assets/js/promotions/front.js`.

### Welcome / exit-intent popup (off by default)

Accessible dialog (focus trap, Esc, labelled fields, honeypot) shown on exit intent (desktop; after the delay on touch devices) and/or after a delay on the first visit, at most once every N days (localStorage) and never again once claimed; guests only and not on the checkout by default. The email is checked with the cart-recovery **BotShield** (and its consent mode: notice / required checkbox / none). The coupon is created by the recovery module's `Coupons::create()` and shaped through its public `pagapress_recovery_coupon` filter (only while the popup is issuing): unique, single use, locked to the email, expiring, with its own type/amount/minimum spend; recovery's daily cleanup deletes it when expired and unused. One code per email (an unused code is reissued). The coupon is applied to the cart immediately (or as soon as it has items), the billing email is pre-filled, and the email is handed to cart recovery when recovery is enabled.

### Side cart rewards bar

When this module is active, the rewards bar's percent/fixed tiers become the virtual coupon `pagapress-sidecart-reward` ("Reward: …") instead of a negative fee. Without the module the old fee is used. The "after discounts" basis does not count the reward's own coupon.

## Performance and safety

- Rules are compiled on save (sorted, ID maps, cheap-first conditions) into one non-autoloaded option + object cache; evaluating a cart needs no query once warm (customer history only when a rule uses it, then cached).
- One evaluation per totals pass, memoized by cart/customer/currency signature within the request. Item prices are always recomputed from the original price kept in cart item data (`pagapress_promo_orig`), so repeated `calculate_totals()` calls never compound.
- **Safety valve**: if evaluation throws, no promotions are applied for that pass (original prices, no rule coupons), the error is logged (Diagnostics debug log, or the WC logger `pagapress` for errors) and a notice is shown on Paga admin screens for a day. Every hook is wrapped so the Store API never fatals. A slow evaluation (over 50 ms, `pagapress_promotions_budget_ms`) is only logged: customers keep their discount.
- Multi-currency: promotions are worked out in the shop's own currency. When a switcher converts prices as they are read, cart discounts and buy X get Y are converted with the price of each line (`VirtualCoupons::converted()`), amounts included, and the rate filter below is not used. For other switchers percentages are right and fixed amounts, fixed prices and spending goals stay in the shop's currency; return the rate from `pagapress_promotions_currency_rate` to have Paga multiply them (only for switchers that do not convert the price Paga sets afterwards, or it converts twice). When a known switcher is active and the shop uses an amount somewhere (a promotion, a side cart goal, an order bump, an after-purchase offer or a fee for a delivery time), the Overview and Diagnostics say where; Promotions says it when a promotion does. Promotions and goals are left out while something uses that filter (`CurrencySwitchers`; the filter `pagapress_currency_switchers` changes the list of switchers found).

## Data

- Option `pagapress_promotions_rules` (source), `pagapress_promotions_compiled` (compiled), both not autoloaded.
- Table `{prefix}pagapress_promo_usage` (rule_id, order_id, discount, order_total, currency; unique order+rule). A row exists only while the order counts: it is added once the order is paid and removed when it is cancelled, failed or fully refunded.
- Table `{prefix}pagapress_promo_places` (rule_id, order_id, user_id, person; unique order+rule): orders that hold a place of a limited promotion. `person` is a keyed hash of the email address. Erasing an order's personal data empties `user_id` and `person`.
- Session `pagapress_promo_seen`: limited promotions in the total the shopper last saw.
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
- Two shoppers who place the last limited order in the very same second can both get it. A budget ("at most 500 in discounts") cannot be set.
- Recalculating an order in the admin keeps rule-coupon amounts (saved per line); API coupons (side cart reward) recalculate as a plain fixed-cart discount.
- No built-in adapter for any currency switcher: Paga warns instead (see Performance and safety).
- WooCommerce's own incl-tax discount display can show a 1-cent rounding difference in the order "Discount" row (same as with any core coupon); totals and tax are exact.
