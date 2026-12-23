# Paga

Formerly PagaPress. The plugin is called **Paga** on WordPress.org (slug and text domain `paga`); the website stays at [pagapress.com](https://pagapress.com/).

**A free, open source checkout suite for WooCommerce.** One plugin for the checkout, side cart, order bumps, cart recovery, promotions, delivery slots and affiliates. No paid version, no licence key, every feature included.

[Website](https://pagapress.com/) · [Documentation](https://pagapress.com/docs/) · [Live demo](https://demo.pagapress.com/) · [Changelog](https://pagapress.com/changelog/) · [Support the project](https://github.com/sponsors/DemOnJR)

## What it does

| Module | What you get |
|---|---|
| [Checkout](docs/modules/checkout.md) | One-page or multi-step layout, five accessible designs (WCAG 2.2 AA), your logo and colours, a distraction-free page. |
| [Checkout fields](docs/modules/fields.md) | Add, edit, reorder and hide fields, with display rules that also run on the Checkout block. |
| [Address autocomplete](docs/modules/address.md) | Works without an API key (OpenStreetMap); Google Places optional. |
| [Side cart](docs/modules/sidecart.md) | Slide-out cart with a rewards bar, product suggestions, fast checkout and a cart icon for the header. |
| [Order bumps](docs/modules/bumps.md) | Offers at checkout and in the side cart, with templates and a live preview. The list says why an offer does not show. |
| [Thank-you page and offers](docs/modules/upsells.md) | After-purchase offers, a next-order coupon and rule-based content. |
| [Cart recovery](docs/modules/recovery.md) | Reminder emails and SMS, unique coupons, exact-cart links, a bot shield, consent tools and one clear status per cart, and an email when a payment does not go through. |
| [Promotions](docs/modules/promotions.md) | Buy X get Y, quantity tiers, cart discounts, free shipping and gifts, with correct tax and limits per promotion and customer. |
| [Delivery slots](docs/modules/delivery.md) | Delivery dates and pickup times with capacity, cutoffs, holidays, fees, extra preparation days per product, reminders, and customers who move their own date. |
| [Affiliates](docs/modules/affiliates.md) | Referral links and coupons, commission rules, refund reversal, payouts and a link test. |
| [Checkout protection](docs/modules/guard.md) | Attempt limits and lockouts against card-testing attacks, and blocking a customer. |
| [Withdrawal button](docs/modules/withdrawal.md) | For shops that sell to consumers in the EU: a two-step online withdrawal, also for guests, with a confirmation by email and a list of requests. |
| [Reports](docs/modules/analytics.md) | Funnel and revenue per tool, measured on your own server. |
| [Diagnostics](docs/modules/diagnostics.md) | Known conflicts, a report for support, a checkout without Paga to compare, safe mode, a hook inspector, and all settings as a file for another shop. |
| [Texts and languages](docs/modules/texts.md) | Reword what shoppers read, and translate it with WPML or Polylang. |

## Principles

- **Compatibility first.** Paga restyles and extends WooCommerce's own checkout. It keeps the form, the submit request and the hooks, and never removes another plugin's handlers, so payment gateways keep working.
- **Classic checkout and Checkout block.** Both are supported; each module's page says what differs.
- **No lock-in.** There is no licence and no kill switch. `?pagapress_bypass=1` shows the default checkout, and safe mode switches everything off.
- **Your data stays on your server.** No external service is required. The few optional ones are listed in `readme.txt` under "External services".

## Requirements

WordPress 6.3+, WooCommerce 8.2+, PHP 7.4+. Compatible with High-Performance Order Storage (HPOS).

## Install

Download the latest zip from the [releases page](https://github.com/DemOnJR/pagapress.com-plugin/releases) or from [demo.pagapress.com/pagapress.zip](https://demo.pagapress.com/pagapress.zip), then upload the zip under **Plugins → Add New → Upload Plugin**. WooCommerce must be active.

## Development

A shop to work in, with your copy of the plugin (Docker needed):

```bash
cd dev && docker compose up -d
docker compose exec -T cli sh wp-content/plugins/paga/tests/e2e/setup.sh   # the first time: WordPress, WooCommerce and test products
```

It opens at http://127.0.0.1:8089 (admin / admin, local only), and the emails it sends at http://127.0.0.1:8026.

| Check | Command |
|---|---|
| Unit tests (plain PHP, no WordPress) | `docker run --rm -v "$PWD:/app" -w /app php:8.3-cli php tests/run.php` |
| Full order test: buys on the classic checkout and the Checkout block with a real browser, then runs WordPress.org's Plugin Check | `bash tests/e2e/run.sh` (needs Docker, Node and Google Chrome) |
| Translation template, after changing a text | `docker run --rm -u 0 -v "$PWD:/app" -w /app wordpress:cli-php8.3 bash bin/make-pot.sh` |
| Release zip | `bash bin/build-zip.sh` |

Every pull request runs all of these, plus a PHP 7.4 syntax check and the order test on the oldest supported WordPress and WooCommerce. Architecture notes are in [SPEC.md](SPEC.md), and the actions and filters in [docs/HOOKS.md](docs/HOOKS.md).

## Contributing

Bug reports, ideas and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security problems privately, as described in [SECURITY.md](SECURITY.md).

## Support the project

Paga is free for everyone. If it earns its place in your shop, you can [support its development](https://github.com/sponsors/DemOnJR). Nothing is unlocked by a donation: you already have everything.

## Licence

[GPL-2.0-or-later](LICENSE).
