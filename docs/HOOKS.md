# Paga — hooks index

Each module documents every hook it exposes in `docs/modules/<id>.md`:
[checkout](modules/checkout.md) · [fields](modules/fields.md) · [address](modules/address.md) · [bumps](modules/bumps.md) · [sidecart](modules/sidecart.md) · [upsells](modules/upsells.md) · [recovery](modules/recovery.md) · [analytics](modules/analytics.md) · [diagnostics](modules/diagnostics.md) · [guard](modules/guard.md) · [delivery](modules/delivery.md) · [promotions](modules/promotions.md) · [affiliates](modules/affiliates.md) · [withdrawal](modules/withdrawal.md). Texts and translations: [texts](modules/texts.md)

## Core
| Hook | Type | Purpose |
|---|---|---|
| `pagapress_modules` | filter | Add/replace module classes (each implements `PagaPress\Modules\ModuleInterface`). |
| `pagapress_loaded` | action | After all enabled modules booted (`init` priority 0). |
| `pagapress_is_bypassed` | filter | Force/deny bypass mode (stock Woo checkout). |
| `pagapress_template_path` / `pagapress_template_vars` | filter | Template resolution / variables. Theme override: `yourtheme/pagapress/<name>.php`. |
| `pagapress_currency_switchers` | filter | `( string[] $names )` currency switchers found on the site. An empty list means no warning about typed amounts. |
| `pagapress_translatable_texts` | filter | `( array $texts )` name => text that the owner typed, offered to WPML and Polylang ([texts](modules/texts.md)). |
| `pagapress_front_data` | filter | The `window.pagapressFront` object. |
| `pagapress_track` | action | `( $event, $props )` — every tracked event (analytics persists it). |
| `pagapress_client_events` | filter | Whitelist of events the browser may send to `wc-ajax=pagapress_track`. |
| `pagapress_store_api_update` | action | `( $action, $data )` — Checkout/Cart block `extensionCartUpdate({namespace:'pagapress'})`. |
| `pagapress_admin_dashboard` | action | Render the Paga → Reports dashboard tab. |
| `pagapress_admin_enqueue` | action | Paga admin screen assets. |
| `pagapress_overview_cards` | filter | Number cards on Paga → Overview: list of `[label, value, note]`. |
| `pagapress_overview_checklist` | filter | Setup steps on the Overview: list of `[id, label, done, url]`. |
| `pagapress_overview_alerts` | filter | "Needs your attention" items on the Overview: list of `[level, message, url]` (level `warning` or `error`). |
| `pagapress_admin_page_actions` | filter | Buttons next to an admin page title: `(array $html, string $page_id, string $tab_key)`. |
| `pagapress_sanitize_settings_<module>` / `pagapress_settings_saved_<module>` | filter / action | Settings save pipeline. |
| `pagapress_activated` / `pagapress_deactivated` | action | Lifecycle. |

## Events (`pagapress_track` and DOM `pagapress:<event>` CustomEvents)
`checkout_view, step_view, email_captured, bump_view, bump_accept, bump_remove, upsell_view, upsell_accept, sidecart_open, reward_unlocked, cart_abandoned, recovery_email_sent, recovery_click, cart_recovered, order_placed`; server-only: `bump_revenue, upsell_revenue, next_coupon_issued, next_coupon_redeemed, promo_applied, affiliate_visit, affiliate_conversion`.

## Order meta (HPOS-safe)
`_pagapress_bumps`, `_pagapress_upsell_parent`, `_pagapress_recovered_cart`, `_pagapress_checkout_layout`, `_pagapress_next_coupon`, `_pagapress_delivery`, `_pagapress_promotions`, `_pagapress_affiliate`.
