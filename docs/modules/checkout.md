# Checkout design & layout (`checkout`)

Skins, a distraction-free focus shell, one-page / multi-step layouts for the classic checkout, trust badges, a "Have a coupon?" disclosure and inline validation.

Checkout block support: **partial** — skin variables, focus shell and trust badges (printed after the block) apply; layouts, multi-step, coupon disclosure and inline validation are classic-only.

## For store owners

Settings: **Paga → Checkout design → Layout & style** (`pagapress-checkout`).

| Setting | What it does |
|---|---|
| Skin | Clean, Bold, Minimal, Dark, Soft. Every skin passes WCAG AA (text 4.5:1, borders 3:1); this is checked by unit tests. |
| Logo URL | Shown in the focus shell header. Empty = theme custom logo, then site name. |
| Primary colour | Optional. The button text colour is picked automatically (white or near-black) and the link colour is darkened/lightened until it reaches 4.5:1 on the skin background. |
| Font | Inherit (theme), System UI, Serif. No web fonts are downloaded. |
| Corner radius | Skin default or 0–20 px. |
| Custom CSS | Only loaded on checkout, thank-you and order-pay pages. |
| Focus shell | Replaces the theme header/footer on checkout / thank-you / order-pay (choose which) with: logo, "Secure checkout" badge, back-to-cart (or continue-shopping) link, footer with privacy/terms links. `wp_head()`, `wp_body_open()` and `wp_footer()` still run, and the page content is printed with `the_content()`, so the Checkout block, shortcodes, tracking, chat widgets and gateway scripts keep working. |
| Checkout layout | **One page** (two columns, sticky order summary), **Multi-step** (Information → Shipping → Payment) or **Keep the WooCommerce/theme layout**. |
| Sticky order summary | Desktop only, and only when the summary fits on the screen (otherwise it scrolls normally so the place-order button is always reachable). |
| Collapsible order summary on mobile | A "Show order summary · total" toggle above the order table on small screens. Payment methods stay visible. |
| Coupon field | WooCommerce default, or a "Have a coupon?" disclosure inside the order summary (uses WooCommerce's own `apply_coupon` request). |
| Inline validation | Red/green field states and the error message next to the field, on blur. |
| Express checkout heading | Heading of the express area, which only appears when something hooks into `pagapress_checkout_express`. Gateway buttons (Apple Pay, Google Pay, PayPal…) are **never moved**; they stay where the gateway renders them. |
| Trust badges / Guarantee text | Shown below the place-order button. |

### Multi-step
* Steps are shown/hidden with JavaScript on the **same** WooCommerce form: no extra requests, the order is still placed through WooCommerce (`wc-ajax=checkout`). Without JavaScript the page is a normal one-page checkout.
* Information = billing details (+ account creation). Shipping = shipping address, order notes and other "additional" fields; it is skipped automatically when there is nothing to fill in (e.g. virtual products and no notes). Payment = a recap (contact and address, each with a "Change" button, and the chosen shipping method, which has none) next to the order summary with the payment methods and place-order button.
* "Continue" validates the visible fields of the step (WooCommerce `validate-required` / `validate-email` / `validate-phone` classes + HTML5 validity). Pressing Enter in a field continues instead of submitting.
* If WooCommerce returns an error for a field on an earlier step, the customer is taken back to that step and the field is focused.
* Accessibility: the stepper is a `<nav>` with an ordered list; the current step has `aria-current="step"`, completed steps say "(completed)" to screen readers; focus moves to the step heading and the change is announced through an `aria-live` region; all targets are ≥ 44 px; reduced motion is respected.

### Bypass
Admins can open `/checkout/?pagapress_bypass=1` to see the stock WooCommerce checkout at any time.

## For developers

### Template overrides
Copy from `wp-content/plugins/paga/templates/checkout/` to `yourtheme/pagapress/checkout/`:

| Template | Purpose |
|---|---|
| `form-checkout.php` | Replaces `woocommerce/templates/checkout/form-checkout.php` via `woocommerce_locate_template` (priority 20). Keeps **every** standard hook in the original order (`woocommerce_before_checkout_form`, `woocommerce_checkout_before_customer_details`, `woocommerce_checkout_billing`, `woocommerce_checkout_shipping`, `woocommerce_checkout_after_customer_details`, `woocommerce_checkout_before_order_review_heading`, `woocommerce_checkout_before_order_review`, `woocommerce_checkout_order_review`, `woocommerce_checkout_after_order_review`, `woocommerce_after_checkout_form`), `name="checkout"`, `class="checkout woocommerce-checkout"`, `#customer_details .col-1/.col-2`, `#order_review_heading`, `#order_review`. Keep them all if you override it (a unit test checks the shipped template). |
| `stepper.php` | Multi-step progress nav. |
| `express.php` | Express slot. |
| `coupon.php` | "Have a coupon?" disclosure. |
| `trust.php` | Trust badges + guarantee. |
| `shell.php`, `shell-header.php`, `shell-footer.php` | Focus shell. |

Multi-step markup contract (if you override): panels carry `data-pagapress-panel="information|shipping|payment"`, step headings `id="pagapress-step-title-{step}" tabindex="-1"`, buttons `data-pagapress-next`, `data-pagapress-back`, `data-pagapress-goto`. Scripts can keep the shopper on a step by cancelling the `pagapress:leave_step` event (`detail.panel`), and add a line to the recap in `pagapress:recap` (`detail.rows`, each `[label, text, step to change it in]`).

### Hooks

| Hook | Type | Description |
|---|---|---|
| `pagapress_checkout_express` | action `( WC_Checkout $checkout )` | Express pay slot above the form. Only printed when something is hooked. |
| `pagapress_checkout_before_form` | action `( string $layout )` | Right before our `<form>` (after Woo's `woocommerce_before_checkout_form`). |
| `pagapress_checkout_shell_before_content` / `pagapress_checkout_shell_after_content` | action `( string $page )` | Inside the focus shell `<main>`. |
| `pagapress_checkout_layout` | filter `( string $layout )` | `one-page` \| `multi-step` \| `standard`, per request. |
| `pagapress_checkout_override_template` | filter `( bool $use, string $template )` | Return false to keep the theme/Woo `form-checkout.php`. |
| `pagapress_checkout_use_shell` | filter `( bool $applies, string $page_type )` | Force the focus shell on/off. |
| `pagapress_checkout_steps` | filter `( array $steps )` | Step labels (`information`, `shipping`, `payment` keys must stay). |
| `pagapress_checkout_skin_vars` | filter `( array $vars, string $skin )` | CSS custom properties (`--pagapress-*`). |
| `pagapress_checkout_trust_badges` | filter `( array $badges )` | id => label. |
| `pagapress_checkout_shell_vars` | filter `( array $vars )` | Logo, links, back URL… for the shell templates. |

JS: `document` receives `pagapress:checkout_step` (`detail.step`, `detail.index`) on every step change; `PagaPress.checkoutSteps.go('payment')` switches steps; `PagaPress.validateCheckoutContainer(el)` validates a container. Events tracked: `checkout_view`, `step_view`.

Order meta: `_pagapress_checkout_layout` (`one-page`, `multi-step`, `standard`, or `block`).

CSS tokens: `--pagapress-bg, --pagapress-surface, --pagapress-text, --pagapress-muted, --pagapress-border, --pagapress-primary, --pagapress-primary-contrast, --pagapress-link, --pagapress-danger, --pagapress-success, --pagapress-radius, --pagapress-font, --pagapress-shadow, --pagapress-focus` on `body.pagapress-page`. Body classes: `pagapress-page`, `pagapress-skin-{skin}`, `pagapress-layout-{layout}`, `pagapress-shell`, `pagapress-coupon-inline`, `pagapress-inline-validation`.

To colour one button, set the tokens on it: `.pagapress-step-next { --pagapress-primary: #111; --pagapress-primary-contrast: #fff; }`. A plain `background` with a single class does not win: Paga's own button rules are stronger than that, because themes restyle every button on the page.

### Known limitations
* Multi-step: payment methods stay inside `#order_review` (in the summary column) because WooCommerce renders them there and we never move gateway DOM; on desktop the payment step therefore shows the recap on the left and payment on the right.
* Collapsed panels use `display:none`. Gateways that measure their iframe only on load should re-measure when shown (Stripe, PayPal and WooPayments do).
* Block checkout: trust badges are printed after the whole Checkout block (its inner blocks are React-rendered).
