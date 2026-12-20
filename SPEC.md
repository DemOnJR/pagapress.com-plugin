# PagaPress — Spec & Architecture

All-in-one WooCommerce checkout suite built to fix what users complain about in CheckoutWC and the
cart-abandonment plugins (see `../checkoutwc-research/research/00-SYNTHESIS.md` and `r5-cart-abandonment.md`).

Slug `pagapress` · text domain `pagapress` · PHP namespace `PagaPress\` · prefix `pagapress_` · PHP 7.4+ · WP 6.3+ · WC 8.2+ · GPL-2.0+.

## 0. Design principles (each maps to a researched pain point)
| # | Principle | Pain point it fixes |
|---|---|---|
| P1 | **Compatibility-first.** Never replace WooCommerce's checkout pipeline. Never `remove_all_actions()` / unhook other plugins. Our `form-checkout.php` override keeps **every** standard hook in the original order; checkout still posts to Woo's own `wc-ajax=checkout`; thank-you page keeps `woocommerce_thankyou*` hooks. | Gateway/carrier/tracking conflicts (#1–#3 in CheckoutWC synthesis) |
| P2 | **Our own features use our own endpoints** (`wc-ajax=pagapress_*`), then fire Woo's standard events (`update_checkout`, `wc_fragment_refresh`, `added_to_cart`) so everyone else re-renders normally. | Same |
| P3 | **Block checkout is a first-class target** for everything that can work there (skin, focus shell, bumps via `extensionCartUpdate`, abandonment capture via Store API hooks, side cart, thank-you, analytics). Multi-step + field editor are classic-only and the admin says so honestly. | Block checkout gap |
| P4 | **Never breaks a live store.** No licence, no kill switch. `?pagapress_bypass=1` (admins) instantly shows stock Woo checkout. Every module can be disabled independently. | Licence-lapse revert; update regressions |
| P5 | **Performance budget.** Vanilla JS, no build step, assets only on pages that need them, no extra gateway calls, no autoloaded big options, custom tables with indexes + retention purge. | Speed / DB bloat |
| P6 | **Accessible by default (WCAG 2.2 AA / EAA).** Labels, `aria-live` for step changes/errors, focus management, keyboard-only flows, focus-trapped dialogs, reduced-motion, contrast-checked skins. | No audited accessibility anywhere |
| P7 | **No API keys required** for core features (address autocomplete defaults to keyless OSM/Photon; Google optional). | Merchant must buy API keys |
| P8 | **Reliable scheduling** through Action Scheduler (bundled with Woo), never bare WP-Cron. | Abandoned-cart WP-Cron unreliability |
| P9 | **Privacy by design** — consent options, IP hashing, retention purge, WP privacy exporter/eraser, unsubscribe. | GDPR complaints |
| P10 | **Honest metrics** — conversion/bump/upsell/recovery revenue measured from real orders, attributed by order meta. | Vendor-only uplift claims, no attribution |

## 1. File layout
```
pagapress.php          bootstrap (constants, autoloader, compat declarations, Plugin::boot)
uninstall.php               drops tables/options only if setting "delete data on uninstall"
includes/
  Plugin.php                singleton; registers modules; boots enabled ones on plugins_loaded
  Settings.php              option `pagapress_settings` = ['modules'=>[id=>bool], id=>[key=>val]]
  Install.php               dbDelta of every module's tables(); version option `pagapress_db_version`
  Templates.php             render($name,$vars) with theme override yourtheme/pagapress/{name}.php
  Assets.php                url(), version(), enqueue helpers, is_checkout_like()
  Ajax.php                  register front endpoints: Ajax::front($action, callable) → wc_ajax_pagapress_{action}
  Events.php                Events::track($event, $props) → do_action('pagapress_track', $event, $props)
  Context.php               is_block_checkout(), is_bypassed(), current_page_type()
  Modules/ModuleInterface.php, Modules/AbstractModule.php
  Modules/<Name>/...        one folder per module (see §3)
  Admin/Admin.php           menu, page dispatch, settings save handler, old-URL redirects
  Admin/Hub.php             admin map: menu groups, pages, each page's tabs (module screens + settings)
  Admin/Shell.php           shared page layout: header, tab bar, settings forms, cards, empty states
  Admin/Overview.php        PagaPress → Overview (figures, alerts, setup checklist, tool cards)
  Admin/ModulesPage.php     PagaPress → Modules (switch tools on/off)
assets/css|js/<module>/...  per-module assets (vanilla JS, ES2018, no bundler)
templates/                  overridable templates
tests/                      pure-PHP unit tests: `php tests/run.php` (no WP needed; tests/bootstrap.php stubs)
dev/docker-compose.yml      WP + Woo test stack on http://127.0.0.1:8089
```
Autoload: `PagaPress\Foo\Bar` → `includes/Foo/Bar.php`.

## 2. Core contracts (all modules MUST use these)
- **Module** implements `PagaPress\Modules\ModuleInterface` (extend `AbstractModule`):
  `id()`, `title()`, `description()`, `defaults(): array`, `fields(): array` (settings schema), `tables(string $prefix, string $collate): array` (CREATE TABLE SQL for dbDelta), `boot(): void` (only called when enabled and not bypassed for front-end), `admin_boot(): void` (always in admin when enabled), `admin_pages(): array` (`[['slug'=>..,'title'=>..,'render'=>callable]]`: the module's screens; where they sit in the menu and which tab they are is set in `Admin/Hub.php`, and the shared shell prints the page header and tabs, so a screen renders only its content), `block_support(): string` ('full'|'partial'|'none').
- **Settings schema field**: `['key','type','label','help'?,'options'?,'min'?,'max'?,'placeholder'?,'section'?]`; types: `text,secret,textarea,html,checkbox,select,multiselect,number,color,email,url,code,products,categories,roles,json` (`secret` is write-only: never printed back, blank keeps the saved value). Sanitized centrally by `Settings::sanitize_field()`.
- Read options: `$this->opt('key')` (merged with defaults). Global: `PagaPress\Settings::get($module, $key)`.
- **Front AJAX**: `PagaPress\Ajax::front('bump_toggle', [$this,'ajax_toggle'])` → URL from JS `pagapressFront.ajax.replace('%%endpoint%%','pagapress_bump_toggle')`; nonce field `nonce`, action `pagapress-front` (`Ajax::verify()`); reply with `wp_send_json_success/error`.
- **Admin AJAX/REST**: REST namespace `pagapress/v1`, permission `current_user_can('manage_woocommerce')`.
- **JS globals**: `window.pagapressFront = { ajax, nonce, i18n, currency, isBlock, modules:{} }` (localized once by Assets). Modules add `pagapressFront.modules.<id> = {...}` via `Assets::add_front_data($id, $data)`. Shared JS helpers in `assets/js/core/pagapress.js`: `PagaPress.post(endpoint, data)`, `PagaPress.refreshCheckout()` (classic `update_checkout` or block `extensionCartUpdate`), `PagaPress.track(event, props)`, `PagaPress.announce(msg)` (aria-live), `PagaPress.trapFocus(el)`.
- **Events**: `PagaPress\Events::track('bump_accept', ['bump_id'=>1,'value'=>9.5,'order_id'=>0])`; JS `PagaPress.track()` posts to `pagapress_track`. Analytics module persists. Event names: `checkout_view, step_view, email_captured, bump_view, bump_accept, bump_remove, upsell_view, upsell_accept, sidecart_open, reward_unlocked, cart_abandoned, recovery_email_sent, recovery_click, cart_recovered, order_placed`; internal (server-only, written by analytics): `bump_revenue`, `upsell_revenue`.
- **Bypass** persists via a `pagapress_bypass` session cookie (set by `?pagapress_bypass=1`, cleared by `?pagapress_bypass=0`) so wc-ajax / Store API refreshes stay bypassed too.
- **Order attribution meta** (HPOS-safe, via `$order->update_meta_data`): `_pagapress_bumps` (array), `_pagapress_upsell_parent`, `_pagapress_recovered_cart`, `_pagapress_checkout_layout`.
- **Templates**: `PagaPress\Templates::render('checkout/form-checkout', $vars)`; theme override `yourtheme/pagapress/checkout/form-checkout.php`.
- **Hooks we expose**: every module fires `pagapress_{module}_*` actions/filters, documented in `docs/HOOKS.md`.
- **Escaping/i18n**: all output escaped; all strings `__( '…', 'pagapress' )`.
- HPOS: use only `wc_get_order(s)` / order objects, never `get_post_meta` on orders.

## 3. Modules
| id | Folder | What | Block |
|---|---|---|---|
| `checkout` | Checkout | Skins (5 CSS-variable themes + logo/colors/fonts/radius), focus shell (own header/footer, still `wp_head/wp_footer`), layouts one-page / multi-step (JS on the same form, no extra requests), sticky mobile summary, trust badges, guarantee/notice blocks, inline validation, `aria-live` | partial (skin + shell) |
| `fields` | Fields | Field editor (reorder, label, placeholder, required, width, hide, add custom: text/select/checkbox/radio/date/textarea), conditional display (field/country/cart rules), saved to order meta + emails + admin | none (classic) — block uses Woo additional-fields API where available |
| `address` | Address | Autocomplete: Photon/OSM (default, keyless), Google Places (New) optional; country-aware formatting keeping house/flat numbers; postcode→city fill | full |
| `bumps` | Bumps | Order bumps (CPT `pagapress_bump`): product, discount (%/fixed/price), headline/desc/image, slots (before payment, after summary, side cart, thank-you none), rules engine with AND/OR groups, auto-remove when rules stop matching, view/accept tracking | full (Store API update callback) |
| `sidecart` | SideCart | Accessible slide-out cart, open on add-to-cart, qty/remove/coupon, multi-tier rewards bar (free shipping / % or fixed discount / free gift), recommendations (cross-sells/upsells), floating button | full |
| `upsells` | Upsells | Thank-you page add-ons via hooks only: status timeline, next steps, reorder; post-purchase offer → creates linked order and sends to order-pay (works with any gateway; saved methods make it one click) | full |
| `recovery` | Recovery | Cart abandonment recovery (see §4) | full |
| `analytics` | Analytics | `pagapress_events` table, dashboard (funnel, CR, bump/upsell/recovered revenue, by day), GA4 `dataLayer` + DOM `pagapress:*` CustomEvents | full |
| `diagnostics` | Diagnostics | Bypass link, hook inspector (callbacks on checkout hooks), conflict hints, system report, log viewer (`wc_get_logger` source `pagapress`), safe mode | n/a |

## 4. Recovery module requirements
Refined by `r5-cart-abandonment.md`. Baseline:
1. Capture on classic (debounced email field JS) **and** block checkout (`woocommerce_store_api_cart_update_customer_from_request`) **and** logged-in users; optional early capture (add-to-cart email popup / exit intent) off by default.
2. Consent modes: `notice` (default, text under email), `checkbox` (opt-in required), `none`. EU-aware.
3. Abandon after N minutes inactive (default 15). Status machine: active → abandoned → (recovered | lost | unsubscribed); converted if order placed before abandon.
4. **Never email after purchase**: mark converted on `woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed`, `woocommerce_payment_complete`, `woocommerce_order_status_changed` (processing/completed/on-hold) matching session OR email; re-check right before each send (orders by billing email in last 48 h).
5. Sequence of up to 5 steps (delay, subject, preheader, body with merge tags `{first_name} {cart_items} {cart_total} {recovery_link} {coupon_code} {coupon_expiry} {store_name} {unsubscribe_link}`), wrapped with WC email template; per-step unique coupon (single use, restricted to email, expiry days, optional free shipping, auto-cleanup of expired).
6. Action Scheduler jobs; batch size limits; idempotent sends (log table unique cart+step).
7. Bot/spam filters: valid email + MX-less syntactic check, honeypot, UA bot regex, per-IP rate limit, ignore carts below min total, exclude roles/products/categories.
8. Recovery link restores exact cart (items, variations, cart item data, coupons), applies coupon, prefills email, redirects to checkout; click tracked; order attributed `_pagapress_recovered_cart`.
9. Per-cart language stored; emails sent with `switch_to_locale`.
10. Webhooks (abandoned / recovered / lost) with HMAC-SHA256 signature for Zapier/Make/SMS/WhatsApp.
11. Admin: carts list (filters by status/date, search email), cart detail with timeline, manual send/skip/delete, export CSV, stats.
12. Retention purge (default 90 days), privacy exporter/eraser, unsubscribe page.

## 5. v1.1 additions (from `r6-adjacent-plugins.md`)
- `delivery` module: delivery date + time slots with capacity, cutoffs, holidays and slot fees, plus local pickup scheduling (replaces the retired Iconic Delivery Slots).
- upsells: next-order coupon (Retainful-style) and rule-based thank-you content.
- sidecart: fast checkout inside the drawer (the real checkout in an embed shell, so every gateway works), a Buy-now button, and a skip-cart option.

## 6. Roadmap (researched, not built yet; ranked by evidence in r6)
1. True one-click post-purchase charge (off-session saved card per gateway, with a 3-D Secure fallback) and downsell paths — L.
2. A/B testing of bumps, offers, reward tiers and skins, building on the recovery holdout group — M.
3. Automation recipes on the recovery email engine (win-back, review request, post-purchase follow-up) — M.
4. Quantity tiers / BOGO / build-your-own bundles in bumps and the side cart — M.
5. Upsell popup after add to cart and on "Place order" — S–M.
6. Exit-intent/welcome popups, countdown timers, save-for-later, a customizable My Account dashboard, WhatsApp channel — S–M each.
7. Settings importer for Iconic (Flux / Delivery Slots) and CheckoutWC users — S.
Also out of scope: a drag-and-drop visual builder and a Shop-Pay-like buyer network.
