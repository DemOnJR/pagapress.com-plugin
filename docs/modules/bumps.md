# Order bumps (`bumps`)

One-click add-on offers shown on the checkout (classic and Checkout block) and in the side cart.

## For store owners

**Paga → Offers → Order bumps** (`pagapress-bumps`) lists every bump with honest numbers: views, accepts, conversion (accepts ÷ views), orders and revenue. Orders and revenue count paid orders only: a bank transfer is added when you mark it as paid, and cancelled, failed or fully refunded orders are taken off. Revenue is the bump line total (excluding tax), minus refunds. With Reports on, the figures cover the last 7, 30 or 90 days; with it off, they are all-time totals.

Each bump has:

| Field | Notes |
|---|---|
| Offer product | A simple product or a **specific** variation (all attributes set). Variable, grouped and external products cannot be one-click offers. |
| Discount | None, percentage off, fixed amount off, or fixed price. The bump price is never negative and never higher than the product price. |
| Headline / description / image / checkbox label | Headline defaults to the product name, image to the product (or parent) image. |
| Position | Before customer details, before payment methods, after "Place order", after order review, or side cart. On the **Checkout block** every checkout position is shown in the order summary area. |
| Priority | Lower numbers show first. Already-accepted bumps always show first. |
| Active, start, end | Inactive or out-of-schedule bumps are hidden and removed from carts. Dates use the site time zone. |
| Offer product in the cart | Hide the offer when it is already in the cart (default), show it either way, or show it only when it is already in the cart ("one more at half price"). For a variation offer, any variation of the same product counts as "in cart". |
| Display rules | Groups are combined with **OR**; conditions inside a group with **AND**. No rules = show to everyone. |

**Templates.** With no bumps yet, the list shows six ready-made bumps (small add-on with 10% off, one more at half price, protection, gift wrapping, priority handling, last-minute deal in the side cart). "Use this template" opens the form with the headline, description, checkbox label, discount and position filled in; you choose the product. The form also has a "Start from a template" menu. Nothing is saved until you press the save button.

**Live preview.** The form shows the bump card as customers get it (same template and styles, and the Paga checkout colours when that module is on). It follows the form as you change it. A note appears under the card when customers would not see the offer as set up: the product cannot be bought, the discount does not lower the price, or the product ends up free.

Product conditions use a product search (by name or SKU) and show the chosen products by name. Rule conditions: cart contains all of / any of products, cart contains a product from category (child categories count for their parents), subtotal at least / at most, item count at least, logged in (or guest), role, billing country in / not in, coupon applied (empty = any coupon). Bump and free-gift lines are ignored when rules are evaluated, so accepting a bump never changes whether it qualifies. Money comparisons include equality (a €50.00 cart matches "at least 50").

When the rules stop matching (for example the customer lowers a quantity or changes country) an accepted bump is removed automatically (setting "auto remove").

Settings (**Paga → Offers → Settings**, shared with after-purchase offers): max bumps per position, line item label (default "Special offer"), lock bump quantity to 1, auto-remove.

## For developers

- Storage: CPT `pagapress_bump` (non-public), config in post meta `_pagapress_bump` (see `BumpConfig::defaults()`), counters `_pagapress_views`, `_pagapress_accepts`, `_pagapress_removes`, `_pagapress_orders`, `_pagapress_revenue`. Small autoloaded option `pagapress_bumps_active_slots` (slots with an active bump) avoids queries on pages without bumps.
- A bump is a normal cart item with cart item data `pagapress_bump_id`. Price is set in `woocommerce_before_calculate_totals` at priority 20 from the product price at that moment (other plugins' earlier changes are respected, and the base is cached per product object to avoid compounding).
- Order line items get hidden meta `_pagapress_bump_id`; orders get `_pagapress_bumps` = `['ids'=>int[], 'items'=>[['bump_id','product_id','qty','revenue']], 'revenue'=>float]` on `woocommerce_checkout_order_processed` and `woocommerce_store_api_checkout_order_processed` (idempotent).
- Endpoints: `wc-ajax=pagapress_bump_toggle` (`bump_id`, `add`, `source`, `fragments`), `pagapress_bump_render` (`slot`), `pagapress_bump_view` (`bump_ids`, only used when Analytics is off). Block checkout: `PagaPress.refreshCheckout({action:'bump_toggle', bump_id, add})` → `pagapress_store_api_update`.
- Events: `bump_view` (client, once per bump per browser session), `bump_accept`, `bump_remove` (server, `reason` = `customer` | `rules`).
- Pure classes (unit-tested): `RulesEngine`, `Pricing`, `BumpConfig`, `Selector`.
- Editor: `BumpConfig::templates()` / `from_template()`; admin-ajax `pagapress_bump_preview` (nonce `pagapress_bump_preview`, capability `manage_woocommerce`) renders `bumps/bump.php` for the posted form through `AdminPage::preview_data()` and saves nothing.
- Templates: `bumps/slot.php`, `bumps/bump.php` (override in `yourtheme/pagapress/bumps/`).
- JS API: `PagaPress.bumps.renderBlockSlot()`, `PagaPress.bumps.observe()`; DOM event `pagapress:bump-toggled` (`detail: {bump_id, add, slot}`), jQuery `pagapress_bump_toggled`.

### Hooks

| Hook | Type | Args | Purpose |
|---|---|---|---|
| `pagapress_bumps_for_slot` | filter | `string $html, string $slot, array $args` | Render a slot from anywhere (used by the side cart with `side_cart`). Returns `$html` unchanged when there are no active bumps. |
| `pagapress_bumps_context` | filter | `array $context, WC_Cart $cart` | Change the rules context. |
| `pagapress_bumps_records` | filter | `array $records` | Bump records (config, product, availability, in-cart) before selection. |
| `pagapress_bumps_offer_available` | filter | `bool, WC_Product` | Allow/deny a product as an offer. |
| `pagapress_bumps_selected` | filter | `array $bumps, string $slot` | Bumps chosen for a slot. |
| `pagapress_bumps_max_per_slot` | filter | `int $limit, string $slot` | Per-slot limit. |
| `pagapress_bumps_item_price` | filter | `float $price, array $cart_item, array $config, float $base` | Final unit price of a bump line. |
| `pagapress_bumps_cart_item_data` | filter | `array $data, int $bump_id, array $record` | Cart item data when adding a bump. |
| `pagapress_bumps_keep_in_cart` | filter | `bool $keep, int $bump_id, array $cart_item, array $context` | Veto/force auto-removal. |
| `pagapress_bumps_stats` | filter | `array $stats, int[] $ids` | Supply stats (e.g. from Analytics); keys `views, accepts, removes, orders, revenue`. |
| `pagapress_bumps_sanitize_config` | filter | `array $config, array $raw, int $id` | Admin save. |
| `pagapress_bumps_block_targets` | filter | `string[] $selectors` | Where JS mounts the slot in the Checkout block. |
| `pagapress_bumps_accepted` | action | `int $bump_id, string $cart_key, string $source` | After a bump is added. |
| `pagapress_bumps_removed` | action | `int $bump_id, string $source` | After the customer removes a bump. |
| `pagapress_bumps_auto_removed` | action | `int $bump_id, string $cart_key` | After a rules-based removal. |
| `pagapress_bumps_order_attributed` | action | `WC_Order $order, array $data` | After `_pagapress_bumps` is stored. |
| `pagapress_bumps_saved` | action | `int $id, array $config` | After the admin saves a bump. |

Also filters Woo hooks: `woocommerce_get_item_data` (label), `woocommerce_cart_item_quantity`, `woocommerce_store_api_product_quantity_editable`, `woocommerce_update_order_review_fragments`, `render_block_woocommerce/checkout`; and applies `woocommerce_add_to_cart_validation` before adding a bump.
