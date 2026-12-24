# Diagnostics (`diagnostics`)

Tools to find conflicts fast and to switch Paga off safely. Enabled by default; it also runs in bypass/safe mode.

## For merchants

**Paga → Diagnostics → Settings**: a status line, then "Switch Paga off in the shop (safe mode)", "Let anyone compare with the normal checkout", "Keep a log for support", and, folded under "Deleting Paga", "Also erase everything when the plugin is deleted". Keys (read by core, do not rename):

| Key | Meaning |
|---|---|
| `safe_mode` | Disables every Paga front-end feature for everyone (stock WooCommerce checkout). While it is on, Paga's admin pages show a notice with a "Turn off safe mode" link, also when this module is off. |
| `bypass_public` | Allow `?pagapress_bypass=1` for any visitor, not only shop managers (default off). |
| `debug_log` | Write Paga logs to WooCommerce → Status → Logs (source `pagapress`). |
| `delete_data` | "Also erase everything when the plugin is deleted": removes Paga's tables, settings, bumps and offers, and what it stored on products, categories, customers and orders (delivery dates and the promotions used, for example). The orders themselves stay, and so do the answers to your own checkout fields, such as a VAT number. On a network of sites only the main site is cleaned. |

**Paga → Diagnostics** (`pagapress-diagnostics`):

- **Compare with the normal checkout**: a button that opens the checkout with `?pagapress_bypass=1`. While bypassed, shop managers see a small fixed banner "Paga bypass active — this is stock WooCommerce checkout" with an *Exit bypass* link.
- **Known conflicts**: data-driven checks for LiteSpeed ESI and JS defer/combine, WP Rocket delay/defer/combine JS, SiteGround Optimizer, Autoptimize, Perfmatters delay JS, Cloudflare (plugin or `CF-Ray` header → Rocket Loader advice), page-cache plugins / `WP_CACHE`, and other checkout-replacement plugins (CheckoutWC, CartFlows, FunnelKit, Fluid Checkout, Flux). Plus a **Test checkout caching** button that requests the checkout twice as a logged-out visitor. It looks for cache HIT headers and checks that the second answer is a new page (a marker sent in the `X-Paga-Cache-Test` header comes back in the page), so it also finds caches that send no headers. The test request sees the checkout itself, not the cart page an empty cart is normally sent to.
- **Currency switchers**, among the known conflicts: when a known switcher is active and the shop uses an amount somewhere (a promotion, a side cart goal, an order bump, an after-purchase offer or a fee for a delivery time), a warning names those places. Percentages are right in every currency (see `docs/modules/promotions.md`).
- **Report for support** (copy to clipboard): Paga version + modules on/off, WP/WC/PHP/DB versions, HPOS on/off, block or classic checkout/cart, guest checkout, active gateways, active shipping methods per zone, theme, active plugins, past-due Action Scheduler jobs.
- **Log**: last 200 lines of the `pagapress` log (file or database log handler).
- **Hook inspector, for developers** (folded at the end, open for ten minutes after a capture): every callback on `woocommerce_checkout_*`, `woocommerce_before/after_checkout_form`, `woocommerce_review_order_*`, `woocommerce_checkout_fields`, `woocommerce_thankyou`, `woocommerce_before_thankyou`, `woocommerce_payment_complete`, `woocommerce_package_rates`, `woocommerce_cart_calculate_fees`, `woocommerce_before_calculate_totals`, with priority, callback, the plugin/theme it comes from (via Reflection → file path) and file:line. Third-party rows are highlighted. Many plugins register checkout hooks only on the front end, so use **Capture hooks on the checkout page** (opens the checkout with a nonce; the snapshot is stored for 24 h) for the complete picture.

**Paga → Diagnostics → Save & load settings** (`tab=backup`): everything you set up in Paga as one file, to keep it safe or to move it to another shop.

- **In the file**: settings and texts of all tools and which are on, checkout fields, delivery times with pickup places and holidays, promotions, order bumps, after-purchase offers and thank-you content.
- **Not in the file**: orders, carts, figures, affiliates, blocked customers, and passwords and keys (Google, Twilio, webhooks). Settings that belong to one server stay as they are too: safe mode, the log, erasing on delete, the proxy setting and the addresses that are never limited.
- **Loading** has two steps. First you see which shop the file is from, what is in it and which products are not found; then you choose what to load. Settings are replaced. Promotions and offers with the same name are changed, new ones are added, and none is deleted.
- **Products, categories and pages** have other numbers in another shop. Paga finds them by SKU, or by their web address (slug). In a file from the same shop the number counts, also when a product got another address since. If one is missing, it is left out, and what needs it is loaded switched off: promotions, offers, thank-you content, checkout fields (hidden) and cart recovery when it was only for certain categories. The message after loading names them. Pictures are found by their name in the media library.
- **Shipping methods** cannot be matched between shops: check the delivery settings after loading.
- **Undo** puts back what was there before the last file was loaded.

## For developers

```php
\PagaPress\Modules\Diagnostics\Logger::log( 'Something happened', 'info' ); // writes only when debug_log is on
\PagaPress\Modules\Diagnostics\Logger::log( array( 'cart' => 12 ), 'debug' ); // non-strings are JSON-encoded
```
Levels: emergency, alert, critical, error, warning, notice, info, debug.

### Filters
| Filter | Args | Purpose |
|---|---|---|
| `pagapress_diagnostics_conflict_rules` | `array $rules` | Add/change conflict hints. Rule: `['id','severity'=>'warning'\|'info','title','advice','when'=>[ group, … ]]`; a rule matches when any group matches; a group = `['plugins'=>[folder slugs], 'options'=>[['name','path'=>'a.b','compare'=>'truthy'\|'in','values'=>[]]], 'constants'=>[names], 'server'=>[keys]]` (all present lists must match, any entry within a list). |
| `pagapress_diagnostics_inspected_hooks` | `string[] $hooks` | Hooks listed by the inspector. |
| `pagapress_diagnostics_system_report` | `array $sections` | `[section => [label => value \| string[]]]`. |

Pure helpers (unit-tested): `SourceResolver` (hook matching, callback names, Reflection, file → plugin/theme), `ConflictDetector`, `ReportFormatter`.
