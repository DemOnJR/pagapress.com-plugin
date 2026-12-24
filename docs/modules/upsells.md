# Thank-you page & after-purchase offer (`upsells`)

Adds to the WooCommerce thank-you page **through hooks only** (`woocommerce_before_thankyou`, `woocommerce_thankyou`). The thank-you template is never replaced; every standard hook keeps firing. Works the same on the classic template and the block "Order confirmation" template (block support: full).

## For merchants

**Paga → Offers → Settings** has three sections: *Thank-you page*, *After-purchase offer* and *Coupon for the next order*, with a status line on top. Parts of the thank-you page, each switched on or off:

| Feature | Where | Notes |
|---|---|---|
| Order status timeline | `woocommerce_thankyou` @5 | Placed → Processing → Shipped → Delivered (orders without shippable items: Placed → Processing → Completed). Hidden for failed/cancelled/refunded. |
| "What happens next" | `woocommerce_thankyou` @5 | Free HTML. Not shown for failed, cancelled or refunded orders. |
| Customer note echo | `woocommerce_thankyou` @5 | Shows the note the customer typed at checkout. |
| Buy again | `woocommerce_thankyou` @30 | Re-adds the order's items (with variations, through Woo's `woocommerce_order_again_cart_item_data` filter) to the cart and opens the cart. Free gifts are left out. |
| Guest account prompt | `woocommerce_thankyou` @30 | Only for guest orders when guest checkout is allowed, no account exists for the email, and it is the same browser session that placed the order. Uses `wc_create_new_customer()`, links this order, copies addresses and logs the customer in. Earlier guest orders with the same email are linked (`wc_update_new_customer_past_orders()`) only after the customer sets a password through an emailed link, because the email typed at checkout is not verified. Respects "generate password" and "generate username" settings. |
| After-purchase offer | `woocommerce_before_thankyou` @20; for on-hold orders `woocommerce_thankyou` @20 | On top for paid orders. An order still waiting for money (bank transfer, cheque) gets it below the order details, so payment instructions come first. |

### After-purchase offers

Manage them in **Paga → Offers → After-purchase offers** (`pagapress-upsells`, CPT `pagapress_upsell`). Fields: offered product (with a product that has options, the customer picks the size or colour in the offer; choose one variation to offer only that one), discount (% off / amount off / fixed price), headline, description, priority (highest wins), and conditions — all filled-in conditions must match:

- order contains any of these products
- order contains a product in any of these categories (child categories count)
- order total ≥ amount
- paid with one of these payment methods
- skip when the order already contains the offered product (default on)

When several offers fit an order, the first one in the list is shown.

At most **one** offer is shown, only for paid / processing / on-hold orders, only to the same customer (logged-in owner, or the same Woo session that placed the order), with a countdown (default 15 min, server-enforced with 60 s grace) and a "No thanks" button.

**Accepting creates a new linked order** (same customer, billing and shipping address, payment method preselected, the offer item at the discounted price, shipping free by default — or a flat amount, or no shipping line) and redirects to that order's **order-pay page** (`get_checkout_payment_url()`). A customer who goes back without paying finds "Your extra item is waiting for payment" with a **Pay for it now** button on the thank-you page (template `upsells/offer-unpaid.php`).

Honest note: this is *not* a charge without confirmation. It works with **every** gateway. With gateways that support saved payment methods (Stripe, WooPayments, Braintree, …) the customer only picks the saved card and clicks "Pay" — effectively one click. Gateways without tokens need the payment details again. Unpaid linked orders are cancelled after 24 h (configurable, Action Scheduler, group `pagapress`). Woo's own "cancel unpaid orders" job only handles checkout orders, so this is needed.

Both orders get an order note; the new order stores `_pagapress_upsell_parent` (parent id) and `_pagapress_upsell_offer_id`; the parent stores `_pagapress_upsell_child`. Upsell revenue is recorded (event `upsell_revenue`) when the linked order is paid (`woocommerce_payment_complete` / status processing / completed), once per order. The statistics leave it out again if that order is cancelled, failed or fully refunded, and subtract partial refunds.

All forms work without JavaScript (plain POST to `wc-ajax=pagapress_upsell_*`, then redirect).

### Next-order coupon

**Paga → Offers → Settings → Coupon for the next order** (off by default; discount and amount first, the rest under *More coupon options*): discount type (percentage / fixed cart / free shipping) and amount, validity in days (expires at the end of that UTC day; 0 = never), minimum spend on the next order, minimum total of the current order to qualify, exclude sale items, individual use, the order statuses that issue it (default Processing + Completed; on-hold and custom statuses are offered; cancelled/failed/refunded/pending can never issue), "no new coupon for orders that used a next-order coupon", show on the thank-you page, include in the customer "Processing order" and "Completed order" emails (HTML and plain), and a code prefix (`THANKS-7KQ2M9XP`).

- Issued **exactly once per order** (order meta `_pagapress_next_coupon`, plus a short DB lock against concurrent requests) on `woocommerce_order_status_{status}` @5, so the coupon exists before WooCommerce sends the status email in the same request. The email hook also issues it if it is missing.
- Single use (`usage_limit` and `usage_limit_per_user` = 1), restricted to the billing email. Coupon meta `_pagapress_next_coupon_order` = source order.
- Never for Paga upsell child orders (`_pagapress_upsell_parent`).
- If the source order becomes cancelled, refunded or failed **before the coupon is used**, the coupon is moved to the trash (filter `pagapress_upsells_next_coupon_force_delete` deletes it instead) and the order gets a note. A used coupon is kept.
- Thank-you page: `woocommerce_thankyou` @6, template `upsells/next-coupon.php`, with a "Copy code" button (Clipboard API, then `execCommand`, then a select-the-code fallback) and a `role="status"` region that announces "Copied". Without JS the button stays hidden and the code is selectable.
- Redemption: when an order that used a next-order coupon becomes paid / processing / completed, the server event `next_coupon_redeemed` is tracked once (`value` = order total, plus `discount` and `source_order`; order meta `_pagapress_next_coupon_redeemed`). Issuing tracks `next_coupon_issued`. Both are server-side only, so they are not added to `pagapress_client_events`.

### Rule-based thank-you content

**Paga → Offers → Thank-you content** tab: a repeater of content blocks. Each block has an internal name, enabled, heading, HTML, position (*before* or *after* the order details), priority, and conditions: order contains product(s), category (child categories count), order total ≥, paid with, shipped with. For "shipped with", a method type such as `flat_rate` matches every zone and `flat_rate:3` matches one instance. **Every** matching block is shown, highest priority first. Merge tags: `{order_number}`, `{first_name}`, `{email}`, `{account_url}`, `{downloads_url}`. Blocks are not shown for failed, cancelled or refunded orders. **Save and preview with my latest order** saves, then shows inside the admin screen which blocks match the latest processing, completed or on-hold order, with names and email shortened; the real thank-you page is not opened, so nothing is tracked twice. Stored as JSON in the non-autoloaded option `pagapress_upsells_content_blocks`. Hooks: `woocommerce_thankyou` @7 (before; Woo prints the order details @10) and @25 (after). On the block "Order confirmation" template both positions land in the *Additional information* block, because that is where `woocommerce_thankyou` output goes.

## For developers

### Endpoints (wc-ajax, nonce `pagapress-front` + order key)
`pagapress_upsell_accept`, `pagapress_upsell_dismiss`, `pagapress_upsell_reorder`, `pagapress_upsell_account`. Send `pagapress_js=1` to get JSON (`{redirect, …}`) instead of a redirect.

### Filters
| Filter | Args | Purpose |
|---|---|---|
| `pagapress_upsells_accept_handler` | `callable $handler, WC_Order $parent, array $offer` | Replace the default `LinkedOrder` handler, e.g. to charge a saved token directly. Callable signature `( WC_Order $parent, array $offer ): array{order_id:int, redirect:string} \| WP_Error`. Set `_pagapress_upsell_parent` / `_pagapress_upsell_offer_id` on the new order so revenue is attributed when it is paid. |
| `pagapress_upsells_offers` | `array $offers, WC_Order $order` | Candidate offers. |
| `pagapress_upsells_order_context` | `array $ctx, WC_Order $order` | Context used by the conditions (`product_ids`, `category_ids`, `total`, `payment_method`). |
| `pagapress_upsells_selected_offer` | `?array $offer, WC_Order $order, array $ctx` | Override the selected offer. |
| `pagapress_upsells_order_eligible` | `bool, WC_Order` | Whether the order may show an offer. |
| `pagapress_upsells_product_is_valid` | `bool, WC_Product, array $offer` | Extra product checks. |
| `pagapress_upsells_offer_price` | `float, array $offer, WC_Product` | Discounted unit price (store price-entry mode). |
| `pagapress_upsells_timeline_status_map` | `array $map, WC_Order` | `status (no wc- prefix) => stage index` (0 placed, 1 processing, 2 shipped/completed, 3 delivered). Map custom statuses here, e.g. `'in-transit' => 2`. |
| `pagapress_upsells_timeline_labels` | `array, WC_Order` | Stage labels. |
| `pagapress_upsells_next_steps_html` | `string, WC_Order` | "What happens next" HTML. |
| `pagapress_upsells_show_account_prompt` | `bool, WC_Order` | Show/hide the guest account prompt. |
| `pagapress_upsells_reorder_item` | `bool, WC_Order_Item_Product, WC_Order` | Exclude items from "buy again". |
| `pagapress_upsells_reorder_redirect` | `string $url, WC_Order` | Where "buy again" goes (default cart). |

| `pagapress_upsells_next_coupon_block_reason` | `string $reason, WC_Order, array $settings` | `''` = issue; otherwise a reason code (`status`, `min_total`, `upsell_child`, …). |
| `pagapress_upsells_next_coupon` | `WC_Coupon, WC_Order, array $settings` | Adjust the coupon before it is saved (e.g. product restrictions). |
| `pagapress_upsells_next_coupon_view` | `array $vars, WC_Order` | Thank-you / email view model (`code, heading, offer, terms, shop`). |
| `pagapress_upsells_next_coupon_emails` | `string[] $email_ids` | Emails that include the coupon (default `customer_processing_order`, `customer_completed_order`). |
| `pagapress_upsells_next_coupon_force_delete` | `bool $force, WC_Order` | Delete instead of trash when revoking. |
| `pagapress_upsells_content_blocks` | `array $blocks` | All content blocks. |
| `pagapress_upsells_content_block_html` | `string $html, array $block, WC_Order` | One block's HTML (then `wp_kses_post`). |

The order context (`pagapress_upsells_order_context`) now also has `shipping_methods` (method ids and `method_id:instance_id`), and offer and content conditions accept `shipping_methods`.

### Actions
`pagapress_upsells_next_coupon_issued( $data, $order )`, `pagapress_upsells_next_coupon_revoked( $data, $order )`, `pagapress_upsells_next_coupon_redeemed( $coupon_id, $order, $code )`, `pagapress_upsells_content_saved( $blocks )`, `pagapress_upsells_accepted( $result, $parent, $offer )`, `pagapress_upsells_dismissed( $offer_id, $order )`, `pagapress_upsells_before_linked_order_save( $order, $parent, $offer )`, `pagapress_upsells_revenue( $linked_order )`, `pagapress_upsells_reordered( $order, $added, $skipped )`, `pagapress_upsells_account_created( $user_id, $order )`, `pagapress_upsells_offer_saved( $post_id )`, Action Scheduler `pagapress_upsells_cancel_unpaid`.

### Events (`PagaPress\Events::track`)
`next_coupon_issued` (order_id = source order, object_id = coupon id), `next_coupon_redeemed` (order_id = the order that used it, value = its total), `upsell_view` (first display; object_id = offer id, order_id = parent), `upsell_accept` (order_id = linked order, value = its total), `upsell_revenue` (when the linked order is paid). DOM: `pagapress:upsell_accept`.

### Order meta
Parent: `_pagapress_upsell_offer` (`{id, shown, expires, status}`), `_pagapress_upsell_session` (hashed Woo session), `_pagapress_upsell_child`. Linked: `_pagapress_upsell_parent`, `_pagapress_upsell_offer_id`, `_pagapress_upsell_revenue_tracked`; line item `_pagapress_upsell_offer`.

### Templates (override in `yourtheme/pagapress/upsells/`)
`offer.php`, `timeline.php`, `next-steps.php`, `customer-note.php`, `buy-again.php`, `account-prompt.php`, `next-coupon.php`, `next-coupon-email.php`, `next-coupon-email-plain.php`, `content-block.php`.

Pure classes (unit-tested): `Rules`, `NextOrderRules` (eligibility, coupon properties, code format, revoke decision), `ContentBlocks` (normalise, select, merge tags).
