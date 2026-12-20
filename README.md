# PagaPress

An all-in-one, **compatibility-first** WooCommerce checkout suite. It covers the same ground as CheckoutWC (templates, one-page and multi-step checkout, order bumps, side cart, post-purchase offers, address autocomplete) and adds a full **cart-abandonment recovery** engine. Each feature is designed around a complaint users raise about the existing plugins.

Research sources: `../checkoutwc-research/research/00-SYNTHESIS.md` (CheckoutWC) and `../checkoutwc-research/research/r5-cart-abandonment.md` (CartFlows CAR, Tyche, CartBounty, Retainful, FunnelKit, YITH, AutomateWoo, Klaviyo/Omnisend/Mailchimp, Jilt).

## Researched complaints and how PagaPress answers them
| Complaint (source) | PagaPress |
|---|---|
| Gateway, carrier and tracking conflicts caused by replacing Woo's checkout pipeline and calling `remove_all_actions()` (CheckoutWC #1–#3) | Keeps Woo's own checkout form, its `wc-ajax=checkout` submit, every standard hook and the thank-you page. PagaPress's features run on separate `wc-ajax=pagapress_*` endpoints and then fire Woo's standard refresh events. |
| No block-checkout support (CheckoutWC, many CAR plugins) | Block checkout is a first-class target: skins, focus shell, bumps (Store API `extensionCartUpdate`), side cart, address autocomplete, abandonment capture (Store API hooks), thank-you page and analytics. The admin shows block support per module. |
| A lapsed licence switches the live checkout back to default (CheckoutWC) | There is no licence or kill switch. `?pagapress_bypass=1` and safe mode are there for debugging. |
| Price, from $249 a year (CheckoutWC) | Free/GPL: every module, with no paid tiers. |
| Limited layout and field control | Field editor with reorder, custom fields and conditional rules; one-page or multi-step layouts; 5 skins; template overrides. |
| Merchants must buy address API keys | Keyless OSM/Photon autocomplete by default (Google optional). A country-aware formatter keeps house and flat numbers, fixing the UK bug reported against CheckoutWC. |
| No accessibility statement anywhere (EAA 2025) | Built to WCAG 2.2 AA: ARIA combobox, focus-trapped dialogs, `aria-live` announcements for steps and errors, 44 px targets, reduced motion. |
| Emails sent after purchase; carts falsely marked abandoned (CAR) | A cart is marked converted on any order status and any checkout type, and live orders are re-checked before every send. |
| WP-Cron unreliability (CAR) | One Action Scheduler dispatcher, a detector for a dead scheduler and a health panel. |
| Spam and bot carts, including Google Storebot (CAR) | Free bot shield: honeypot, timing check, bot user agents, disposable domains, MX check, typo suggestions, rate limits and blocklists. |
| Block checkout or guest carts not captured (CAR) | Captured server-side from cart hooks, on classic checkout via a debounced JS save, and on the block checkout through the Store API. |
| DB bloat (CAR) | Indexed custom tables, batched retention purges, no big autoloaded options. |
| Coupon abuse and coupon bugs (CAR) | Single-use, email-locked, expiring coupons generated at send time; abuse limits; cleanup of expired coupons. |
| Multilingual emails (CAR) | Locale stored per cart and emails sent with `switch_to_locale`, with a WPML/Polylang filter. |
| GDPR (CAR) | Consent modes, a consent log, hashed IPs, RFC 8058 one-click unsubscribe, WP exporter and eraser, retention purge. |
| Vendor-only uplift claims, no attribution | Conversions, bump and upsell revenue and recovered revenue are measured from real orders and order meta. A **holdout group** measures true recovery uplift. |
| SaaS lock-in (Jilt shut down in 2022) | Everything runs inside WordPress. Signed webhooks connect to Zapier, Make, n8n or SMS tools. |
| Delivery Slots and Flux Checkout retired by Iconic; Tyche slots not released after cancel (r6) | `delivery` module: date and time slots with capacity, cutoffs, holidays and slot fees, plus pickup scheduling. A race-safe lock re-checks capacity at order time, and the slot is released on cancel, refund or trash. |
| Leaving the shop page to check out (r6: Barn2 Fast Cart, CartFlows) | Drawer checkout runs the *real* checkout inside the side cart, so every gateway works. Buy now and skip-cart options too. |
| Repeat purchases (r6: Retainful) | Next-order coupon: issued once, single-use and email-locked, revoked if the order is cancelled or refunded. Rule-based thank-you content. |
| BOGO / tiers / "You saved" locked in Pro; wrong VAT with negative fees; block-checkout breakage (r7: Flycart, Advanced Coupons, RightPress) | `promotions` module, free: item price / tiers / BOGO / cart / shipping / gift phases with stacking and exclusivity, caps and a trace. Discounts are tax-correct (`set_price` + virtual coupons, never negative fees). "You saved" appears everywhere, plus promo links and an exit-intent coupon. |
| Affiliate visits tracked but no commission (cache, Store API); refunds not reversed; add-on creep (r8) | `affiliates` module, free: server-side attribution through cache and the Checkout block, and affiliate coupons. A 7-level commission resolver, hold periods and line-level refund reversal with clawback. Fraud flags, payout batches (CSV and store credit), and an affiliate dashboard in My Account. |

## Modules
`checkout` · `fields` · `address` · `bumps` · `sidecart` · `upsells` · `recovery` · `analytics` · `diagnostics` · `guard` · `delivery` (opt-in) · `promotions` · `affiliates` (opt-in). Each can be switched on or off under **PagaPress → Settings → Modules**. Docs for each module are in `docs/modules/`; the architecture and roadmap are in `SPEC.md`. Research: `../checkoutwc-research/research/` r1–r8.

## Verification status (2026-11-06, v1.1.0, WooCommerce 11.2.2, PHP 8.3)
- **v1.1 suite:** 252 unit tests pass across 26 files, lint is clean, and the debug log stays empty.
  - With all 12 modules on, every front page and all 13 admin screens render without errors.
  - A combined Store API order charged the $5 slot fee and reserved the booking (released on cancel), and the recovery cart was marked converted.
  - Delivery, promotions, affiliates, the next-order coupon and the drawer checkout were each verified live by their builders; see `docs/modules/*.md`.
- **v1.0 checks below:** 126 unit tests at that point, with `php -l` and `node --check` clean on every file and the debug log empty during the flows.
- **Block checkout, end to end:**
  - Side cart opens on a block add-to-cart; the rewards bar unlocks free shipping.
  - Focus shell, bump at −50% via the Store API, trust badges and the typo hint (gmial → gmail) all work; Photon address search returns formatted results.
  - COD order placed, with `_pagapress_bumps` attribution and both captured carts marked converted.
  - Thank-you page shows the timeline, next steps, buy-again and account prompt.
- **Classic checkout, end to end:** multi-step layout (focus moves to each step heading, `aria-live` announces the step), bump, COD order.
- **Recovery, end to end:**
  - Server- and JS-side capture with consent logged.
  - Dispatcher marks the cart abandoned, then sends step 1 with RFC 8058 headers.
  - The link restores the cart in a fresh session and prefills email and name (UTM params added, click tracked; scanner UAs are ignored).
  - Order is attributed `_pagapress_recovered_cart`, status `recovered`, with events recorded.
- **Admin:** all screens render with no PHP warnings; REST returns 401 when not logged in. Every front endpoint verifies a nonce; no `remove_all_actions`.
- **Email delivery (Mailpit SMTP, `dev/`):**
  - Recovery mail is delivered as multipart/alternative (HTML + plain text) with RFC 8058 headers.
  - Mailpit's HTML check scores 92% email-client support.
  - Single-use, email-locked, expiring coupon; the link auto-applies it (fixed: coupon was applied before the billing email was set).
- **Accessibility (axe-core 4.10, WCAG 2.0/2.1/2.2 A+AA):** 0 violations on:
  - block checkout
  - side-cart dialog (focus trap, Escape, focus return)
  - classic multi-step: every step, plus the error state with `aria-invalid`, described-by and announcement
  - thank-you page with post-purchase offer (`role=timer`, `aria-live=off`)
  - order-pay page
  - all 5 skins (fixed: Woo notices on the Dark skin were 2.37:1)
- **Compatibility:** WooCommerce Stripe Gateway 11.1.1, WooCommerce PayPal Payments 4.2.0 and WP Super Cache 3.1.5 active.
  - Both checkouts load and a COD order completes, with an empty PHP debug log.
  - The hook inspector attributes Stripe's and PayPal's checkout callbacks to their plugins.
  - With the page cache on, checkout and cart are never cached (`no-cache, private`).
  - Stale nonces from cached pages self-heal: core JS fetches a fresh nonce and retries once on 403.
- **Not yet covered:**
  - live payments through Stripe/PayPal (needs sandbox API keys)
  - WP Rocket / LiteSpeed (LiteSpeed needs a LiteSpeed server)
  - multilingual sending with WPML/Polylang installed
  - manual screen-reader session (NVDA/VoiceOver)

## Development
```bash
cd dev && docker compose up -d        # WP + Woo at http://127.0.0.1:8089 (admin/admin)
docker compose exec -T cli wp plugin activate pagapress
```
Unit tests (pure PHP, no WP needed):
```bash
MSYS_NO_PATHCONV=1 docker run --rm -v "$PWD:/app" -w /app wordpress:cli-php8.3 php tests/run.php
```
