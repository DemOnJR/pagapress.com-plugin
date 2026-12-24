# Checkout fields (`fields`)

Field editor for billing, shipping and additional (order) fields: reorder, label, placeholder, required, width, hide, custom fields, conditional display. Values are saved on the order (HPOS-safe) and shown in the admin, emails and the thank-you page.

Checkout block support: **partial**. On the block, a changed label or Required works on WooCommerce's address fields (company, street, apartment, city, state, postcode; the Billing entry counts for both addresses). Everything else about WooCommerce's own fields, and field widths, is classic `[woocommerce_checkout]` only; the editor marks it. On WooCommerce 8.9+ custom fields are also registered on the Checkout block with `woocommerce_register_additional_checkout_field()` (feature-detected), in the editor's order and with their default value; their display rules run there from WooCommerce 9.9 (see [Display rules on the Checkout block](#display-rules-on-the-checkout-block)).

## For store owners

**Paga → Fields & address → Field editor** (`admin.php?page=pagapress-fields`).

* Tabs: Billing, Shipping, Additional / order.
* Reorder with the drag handle (mouse) or the ↑ / ↓ buttons (keyboard; the new position is announced to screen readers).
* Per field: label, required, width (full/half — half fields pair up automatically), hide, and under **Settings**: placeholder, conditional display, and for custom fields type, options, default value and where to show the value.
* Types of your own fields: Short text, Longer text, Dropdown, One choice (buttons), Tick box, Date, Phone number, Email address, Number. The choices of a dropdown or of buttons: one per line, `value|Label`.
* Fields added by **other plugins** are listed (badge "Other plugin") and are kept untouched unless you change them or tick **Hide**. Fields not in your saved configuration (e.g. a plugin installed later) are always kept.
* `billing_email`, `billing_country` and `shipping_country` cannot be hidden or have display rules (WooCommerce needs them): they are always shown. Rules saved for them by an earlier version are ignored.
* Only what you change is stored, so WooCommerce's per-country labels (e.g. "ZIP Code" vs "Postcode") keep working for fields you did not touch. If you do change the label/required flag of an address field, it is applied to every country (also when the customer switches country), except that a field is never required in a country where WooCommerce hides it (e.g. the postcode in the United Arab Emirates).
* **Reset to WooCommerce defaults** deletes your configuration (values already on orders are kept).

### Conditional display
Show a field only when **all** / **any** of its rules match:

| Rule | Operators |
|---|---|
| Another field | equals, does not equal, is empty, is not empty (checkboxes: compare with `1`/`yes`) |
| Country (billing or shipping) | is one of / is not one of (`DE, AT`) |
| Cart contains product | contains / does not contain (searched by name; saved as product or variation IDs) |
| Cart contains category | contains / does not contain (searched by name; saved as category IDs, parents included) |
| Cart subtotal | is at least / is less than |

Fields are toggled instantly in the browser; on submit the server re-evaluates the rules: a field hidden by its conditions is **never required**, and its value is discarded.

### Settings (Paga → Fields & address → Settings)
**Ask for less when nothing needs shipping** (off by default): for a cart of downloads and services the checkout asks for name, email and country only. Postcode and state stay where your tax rates depend on them; fields you made required in the editor and your own fields stay. The buyer's saved address is not erased, and carts with anything to ship are unchanged. Works on the classic checkout and the Checkout block (on the block, a cart that starts to need shipping reloads the page once; WooCommerce 8 blocks may still show the phone, which they draw by themselves). On the classic checkout the fields are hidden rather than removed, and postcode/state stay when any country's rates need them.

Answers to your own fields: show them on the order screen / in order emails / on the thank-you page, also with block themes (classic checkout; WooCommerce shows block answers itself). Answers shown in emails are also on the invoices and packing slips of the "PDF Invoices & Packing Slips" plugin. The answers are part of WordPress's personal data export and are erased with it (Tools → Export / Erase Personal Data). Fold "More": apply changes to My Account address forms; register custom fields on the Checkout block; what express pay does with required fields.

### Checkout block
With WooCommerce 8.9+ and "Register custom fields on the Checkout block" enabled, each custom field is registered as `pagapress/{field_key}`:
billing fields → *Contact information* section, shipping fields → address forms (WooCommerce shows address fields in both shipping and billing address forms), order fields → *Additional order information*. Types: text (also used for textarea/tel/email/number, with validation for email/number/tel), select (also radio), checkbox, date (when the WooCommerce version supports it). Width does not apply on the block, and of WooCommerce's own fields only the address labels and Required do. Below WooCommerce 9.9 display rules do not apply either: fields with rules are always shown and optional there. WooCommerce stores and displays those values itself (`_wc_other/pagapress/…`, `_wc_billing/pagapress/…`).

## For developers

### Storage
* Option `pagapress_fields_config` (not autoloaded), JSON:
  `{"billing":[entry…],"shipping":[…],"order":[…]}` with entry `{key, custom?, type?, label?, placeholder?, required?, width?, hidden?, priority, options?, default?, conditions?, show_admin?, show_email?, show_thankyou?, block?}`.
  Sanitized by `PagaPress\Modules\Fields\FieldConfig::sanitize()`.
* Custom keys: `billing_pagapress_*`, `shipping_pagapress_*`, `pagapress_*` (order).
* Order meta: `_{key}` per custom field and `_pagapress_fields` (snapshot: label, value, display value, section, visibility flags) — written with `$order->update_meta_data()` on `woocommerce_checkout_create_order`.

### How it is applied
* `woocommerce_checkout_fields` at priority **9999**, plus `woocommerce_billing_fields` / `woocommerce_shipping_fields` (9999; they note which fields the country hides, and apply the changes when "apply to My Account" is on). The merge (`FieldConfig::apply()`) is idempotent and never removes a field unless its entry says `hidden`.
* `woocommerce_get_country_locale` / `woocommerce_get_country_locale_default` (9999): mirrors changed labels/required flags of address fields (never `required` where the country hides the field). On the classic checkout only what billing and shipping share goes in; `fields.js` sets what differs, because WooCommerce's script knows one label for both.
* `woocommerce_checkout_posted_data` (20): blanks values of fields hidden by conditions; `woocommerce_after_checkout_validation` (20): removes their `{key}_required` / `{key}_validation` errors and validates custom select/radio/number/date values.
* Rule logic: `PagaPress\Modules\Fields\RuleEvaluator` (pure, unit-tested), mirrored in `assets/js/fields/fields.js`. Cart facts are refreshed through the `.pagapress-fields-facts` fragment on `update_order_review`.

### Hooks

| Hook | Type | Description |
|---|---|---|
| `pagapress_fields_config` | filter `( array $config )` | Runtime config (e.g. add fields in code). |
| `pagapress_fields_saved` | action `( array $config )` | After the editor saved (or reset: empty array). |
| `pagapress_fields_cart_facts` | filter `( array $facts )` | `products`, `categories`, `subtotal` used by cart rules. |
| `pagapress_fields_order_saved` | action `( WC_Order $order, array $snapshot )` | After custom values were added to the order (before save). |
| `pagapress_fields_display_values` | filter `( array $values, WC_Order $order, string $where )` | Values shown in admin (`show_admin`), emails (`show_email`), thank-you (`show_thankyou`). |
| `pagapress_fields_cart_is_digital` | filter `( bool $digital )` | Whether nothing in the cart needs shipping (for "Ask for less"). |
| `pagapress_fields_block_field_args` | filter `( array $args, array $entry )` | Args passed to `woocommerce_register_additional_checkout_field()`. |

JS: `document` receives `pagapress:field_toggle` (`detail.key`, `detail.visible`).

Template override: `yourtheme/pagapress/fields/order-fields.php` (thank-you / My Account order view), `fields/admin-page.php`.

Checkout block: the Store API cart carries `extensions.pagapress-fields.digital` while "Ask for less" is on.

### Known limitations
* WooCommerce's address JS may reorder address fields for some countries (country locale priorities); those countries keep WooCommerce's order.
* Display rules do not run on the My Account address forms (there is no cart): fields with rules are always shown there and are optional.

## Express pay (Apple Pay, Google Pay) and required fields

Express buttons pay from the wallet's own sheet and never show your custom fields. Without help, a required custom field makes WooCommerce refuse the order after the customer has approved the payment.

- **Default ("Let the order through and ask after payment"):** on an express order, your custom fields stop being required. The order is saved with the list of answers still owed. The customer sees a short form on the order confirmation page (and on the order in My Account); the answers are stored like any other field value and an order note records them. Until then the admin order screen shows "Missing checkout details".
- **Strict:** the fields stay required, so an express payment fails when they are empty.
- The field editor shows a notice naming the required custom fields this affects.

Detection: the request names its wallet in `express_payment_type` or `payment_request_type` (Stripe, WooPayments; top level or inside the Store API `payment_data`), or it is one of the older payment-request order calls (`wc_stripe_create_order`, `wcpay_create_order`). The marker only counts when the order is paid with a method that has wallet buttons (its id starts with `stripe` or `woocommerce_payments`; add others with `pagapress_fields_express_gateways`), so it cannot be added to a cash-on-delivery or bank transfer order. A customer who edits a card request by hand can still skip the fields; such an order is flagged like any express order. For other wallets use the filters below. Fields with display rules are not asked for after a block express order (whether they were shown is not known).

- Order meta: `_pagapress_fields_missing` (keys still owed), `_pagapress_fields_express` (wallet type).
- Template: `fields/complete-form.php`. Form handler: `admin-post.php?action=pagapress_fields_complete` (order key + nonce).

| Hook | Type | Args | Purpose |
|---|---|---|---|
| `pagapress_fields_express_type` | filter | `string $type, array $params` | Mark a request as express pay (return a non-empty type) or not (`''`). |
| `pagapress_fields_express_gateways` | filter | `string[] $gateways` | Starts of payment method ids that have wallet buttons. |
| `pagapress_fields_completed` | action | `WC_Order $order, string[] $left` | The customer answered fields after an express payment. |

## Display rules on the Checkout block

From WooCommerce 9.9, a custom field's display rules also run on the Checkout block. `BlockSchema` (pure, unit-tested) turns them into the JSON Schema WooCommerce evaluates for `hidden` and `required`, in the browser and again on the server. A required field with rules is required only while it is shown.

| Rule | On the block |
|---|---|
| Country in / not in | Same as classic (billing or shipping country). |
| Cart contains product | Same as classic. |
| Subtotal at least / below | Compares the **order total** (after discounts, with shipping and tax): it is the only amount WooCommerce exposes to the rules. |
| Field equals / not equals / empty / not empty | Works for WooCommerce's address fields, the payment method, the order note and other Paga custom fields. "Equals" matches the value as typed, lower case, upper case or capitalised. |
| Cart contains category | Not possible (WooCommerce exposes product ids, not categories). The field stays visible and optional on the block, and the editor names it. |

Also carried to the block: the order of fields (by position in the editor), a dropdown's placeholder and a field's default value. Still classic-only by WooCommerce's design: field width, radio buttons (shown as a dropdown), text areas (shown as a one-line field) and most edits to WooCommerce's own fields (see the top of this page).
