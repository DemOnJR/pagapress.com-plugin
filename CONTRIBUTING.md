# Contributing to Paga

Thank you for helping. Paga is free and open source, and it gets better with reports and patches from the shops that use it.

## Report a bug

Open an [issue](https://github.com/DemOnJR/pagapress.com-plugin/issues/new/choose) with:

- what you did, what you expected and what happened;
- the versions of Paga, WooCommerce, WordPress and PHP;
- whether the checkout page uses the classic checkout or the Checkout block;
- your payment gateway and any caching or optimisation plugin;
- whether the problem remains with `?pagapress_bypass=1` added to the checkout address (if it does, Paga is probably not the cause).

Do not post order data, customer details or API keys. For a security problem, follow [SECURITY.md](SECURITY.md) instead.

## Suggest a feature

Open an issue that describes the problem you want solved and who has it. A concrete example from a real shop helps more than a list of settings.

## Send a pull request

1. Fork the repository and create a branch from `main`.
2. Keep the change focused: one fix or one feature per pull request.
3. Follow the rules below, add or update unit tests, and update the module's page in `docs/modules/` when behaviour changes.
4. Run the unit tests, and the order test when you touch the cart or the checkout (commands in the [README](README.md#development)). The same checks run on your pull request.
5. Describe what changed and how you checked it.

### Rules of the codebase

- **Never break the checkout pipeline.** Do not replace WooCommerce's checkout form or submit request, and never call `remove_all_actions` or remove another plugin's hooks.
- **Support both checkouts** where WooCommerce allows it: the classic checkout and the Checkout block (Store API).
- **PHP 7.4 syntax**, WordPress coding standards, the `paga` text domain for every string, and escaping on every output. After changing a text, rebuild the translation template.
- **Verify a nonce and a capability** on every request that changes something.
- **No external request** without the shop owner switching the feature on, and document it in `readme.txt` under "External services".
- **No build step for the front end**: plain JavaScript and CSS, loaded only on the pages that need them.
- Templates live in `templates/` and must stay overridable from `yourtheme/pagapress/`.

By contributing, you agree that your work is licensed under the GPL, version 2 or later.
