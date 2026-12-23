# Side cart (`sidecart`)

An accessible slide-out cart with quantity controls, coupons, a rewards bar, product suggestions, order bumps and a cart icon for the header.

## For store owners

**Opening the drawer**: the floating cart button (optional, on the right or left, with an item count), the cart icon `[paga_cart]`, any element with the class `pagapress-open-cart`, any link to `#pagapress-cart`, and automatically after adding to cart (AJAX buttons, product blocks, and normal product-page forms after the redirect).

**Cart icon for a header or menu**: the shortcode `[paga_cart]` (a Shortcode block works) shows an icon with the item count in the colour and size of the text around it. `text="Cart"` adds a word, `total="yes"` adds the cart total. A click opens the side cart, or goes to the cart page where there is no side cart (cart page or checkout turned off, a hidden page, a phone when phones are off). The count comes from the cart fragments, so it stays right with page caching. It prints nothing while the Side cart tool is off.

**Where it shows** (folded on the settings screen): phones, the cart page, the checkout page, order bumps in the cart, and **Hide the side cart on these pages**. On a hidden page no side cart, floating button or rewards bar loads, and add to cart and "Buy now" behave as in WooCommerce.

**Drawer contents**: items with image, name, variation/item data, a quantity stepper and a remove button; order bumps placed in the "Side cart" position; suggestions; coupon box; applied coupons and reward discounts; subtotal; **Checkout** and **View cart** buttons. An empty cart shows a "Continue shopping" link. While a line is being saved its buttons wait; the last quantity asked for wins. The drawer and counts refresh when a page comes back from the browser's memory or the cart changed in another tab.

**Rewards bar** (**Paga → Checkout design → Side cart**, *Rewards bar*): up to 5 goals, each "when the cart reaches an amount → a reward", with an optional text of your own.

- *Free shipping, as in my shipping zones*: no amount to type. The bar takes the minimum of WooCommerce's own "Free shipping" method in the shopper's zone and counts as that method does (prices as displayed, coupons unless the method ignores them, its coupon where it needs one). Paga changes no rate. The goal is not shown when the zone has no such method, a needed coupon is missing, nothing in the cart ships, the country is unknown or not shipped to, or the cart is split into several packages. Before the shopper types an address, the country is the one WooCommerce assumes (see *WooCommerce → Settings → General → Default customer location*).
- *Free shipping* (own amount): all rates cost 0 except local pickup, or only those ticked under "Free shipping applies to" (a method for all zones, or one zone's rate). Hidden when nothing in the cart ships.
- *Percentage discount* / *Money off*: a Paga virtual coupon line "Reward: …" when the Promotions tool is on; a negative cart fee when it is off. A percentage is of the price customers see. Discounts do not stack; the best one reached applies.
- *Free gift*: the product is added at price 0, quantity 1, and removed again below the goal. A product with options needs one option chosen. The goal is hidden while the gift cannot be bought, and a gift that sells out, or whose last piece the shopper is buying, leaves the cart.

Percentage discounts of your own promotions count too: with 10% off, a goal of 60 € needs products for 66.67 €. Under *More reward settings*: whether goals count the cart before or after coupons (not used by the shipping-zone goal), the bar on the cart and checkout pages, and the free shipping methods.

**Other currencies**: goal amounts and money off are multiplied by the rate of the `pagapress_promotions_currency_rate` filter (the one Promotions uses). The shipping-zone minimum is not: it is read from the zone's method, where currency plugins convert it themselves. A plugin that only changes the method's availability can be handled with `pagapress_sidecart_zone_minimum`.

**Look**: the colour, corners and font chosen in *Checkout design → Layout & style* also apply to the side cart, floating button, "Buy now" and the icon's badge. With nothing chosen (or that tool off) they look as before. Right-to-left shops get a mirrored drawer.

**Suggestions**: cross-sells of the cart items first, then (your choice) upsells and/or a product list; hidden, out-of-stock and in-cart products are skipped. Simple products get an "Add" button; others link to the product.

**Other options**: open after add to cart, drawer title, coupon box.

### Fast checkout (Paga → Checkout design → Side cart → Fast checkout)

- **Checkout button: page or drawer.** In *drawer* mode the Checkout button opens your **real checkout page** inside the drawer, as an iframe at `checkout_url?pagapress_embed=1`. The drawer widens to `min(560px, 100vw)` and is full screen on phones. Its heading becomes "Checkout", with a "Back to cart" button and an iframe titled "Secure checkout". Because it is the real page (same URL, same hooks, same `wc-ajax=checkout` / Store API submit), every gateway, shipping and field plugin keeps working.
- **Buy now** on single product pages, for simple and variable products. Variable products use the chosen variation, and the button is disabled until one is chosen. It submits the normal add-to-cart form (quantity, variation, add-on fields) to `product_url?pagapress_buy_now=1`, so it works without JavaScript and with product add-on plugins. Woo's own form handler adds the product, then `woocommerce_add_to_cart_redirect` sends the customer to checkout. In drawer mode the JS submits the form in the background and opens the drawer checkout. An option empties the cart first (applied coupons are removed too).
- **Skip cart page**: `/cart/` redirects to checkout when the cart is not empty and there are no error notices to read. POST requests are not redirected, so cart forms still work. The drawer hides "View cart".

**Embed mode** (`?pagapress_embed=1`, drawer mode and checkout page only): `template_include` @100 (after the checkout module's focus shell @99) renders `templates/sidecart/embed.php`. It calls `wp_head()`, `the_content()` and `wp_footer()` and adds the body class `pagapress-embed`. There is no theme header or footer, no side cart, no floating button and no admin bar. It sends `Content-Security-Policy: frame-ancestors 'self'` (filter `pagapress_sidecart_embed_frame_ancestors`) and never sends `X-Frame-Options: DENY`. WooCommerce itself sends `X-Frame-Options: SAMEORIGIN` on the checkout, which allows a same-origin frame. With an empty cart, the checkout no longer redirects to the cart inside the frame (`woocommerce_checkout_redirect_empty_cart`). An embed URL opened directly (not framed) redirects to the normal checkout.

**Breaking out of the frame** (`assets/js/sidecart/embed.js` runs inside the iframe):
1. Classic checkout: on Woo's `checkout_place_order_success`, unless a gateway handler cancelled it, a redirect to order-received, order-pay or another origin moves the **top window** there.
2. Checkout block: the `wc/store/checkout` store is watched. Once the checkout is complete, the same rule applies to its redirect URL.
3. Server side: a thank-you or order-pay request with `Sec-Fetch-Dest: iframe` and an embed referer gets a tiny page that moves the top window (`templates/sidecart/break-out.php`). The thank-you page therefore renders once, at full size.
4. Client side: thank-you and order-pay pages loaded in the frame named `pagapress-frame` move the top window. This covers browsers without `Sec-Fetch-Dest` and 3-D Secure return chains.
5. Parent: same-origin pages without the embed shell open in the top window. The checkout itself is re-embedded once, e.g. after a login redirect. Other links in the embed open in the top window.

**Fallbacks and limits**: if the frame does not report ready within 20 s, or its document becomes unreadable (cross-origin: an X-Frame-Options/CSP error page or an offsite page), the browser goes to the normal checkout page. Known limits:
- An offsite gateway that navigates the frame *without* going through Woo's success redirect (rare) is invisible to us. The fallback then reloads the checkout page in the top window, and the customer has to retry there.
- 3-D Secure challenges shown as an in-page modal (Stripe, WooPayments) and PayPal popups run inside the frame.
- Express wallets need `allow="payment"`, which the iframe sets, but Apple Pay inside iframes depends on the browser.
- Test your gateways in a real browser before you turn drawer mode on.
- Drawer mode is not used where the drawer is disabled on mobile.

## Accessibility

`role="dialog"` + `aria-modal="true"` + labelled title, focus trap, Esc and overlay click close, focus returns to the opener, focus is restored to the same control after each update, labelled stepper buttons and inputs, `aria-live` announcements ("Cart updated", errors, reward unlocked), 44px targets, visible focus, reduced-motion support.

Drawer checkout: the heading changes to "Checkout" and the close button label to "Close checkout". "Back to cart" returns focus to the Checkout button. The iframe has a `title`, and a focus sentinel after the iframe wraps Tab back to the top of the dialog. Escape inside the frame closes the drawer (postMessage), and the loading and ready states are announced.

## For developers

- Shell printed in `wp_footer`; contents are the Woo fragment `div.pagapress-sc__contents`, plus `span.pagapress-sc-count` and `div.pagapress-rewards--page`, all delivered via `woocommerce_add_to_cart_fragments` (so `wc-ajax=get_refreshed_fragments`, add-to-cart responses and theme mini-carts stay in sync). Contents are fetched lazily on first open and cached in `sessionStorage` per cart hash.
- Endpoints (`PagaPress\Ajax::verify()` nonce): `wc-ajax=pagapress_sc_update_qty` (`cart_key`, `qty`; 0 removes), `pagapress_sc_remove` (`cart_key`), `pagapress_sc_apply_coupon` (`coupon`), `pagapress_sc_remove_coupon` (`coupon`). Each returns `{fragments, cart_hash, count, message}`; the JS then calls `PagaPress.refreshCheckout()` on checkout, `extensionCartUpdate` on block cart, `wc_update_cart` on the classic cart page and `wc_fragment_refresh` (when Woo's cart-fragments script is present). Quantity changes run `woocommerce_update_cart_validation`.
- Recommendation buttons post to Woo's own `wc-ajax=add_to_cart` and trigger jQuery `added_to_cart`.
- Gift lines carry cart item data `pagapress_gift` (= tier index).
- Event: `reward_unlocked` (client, `{tier}`), `sidecart_open` (client).
- Pure classes (unit-tested): `RewardsCalculator`, `Recommendations`, `Rules` (zone goal, currency, hidden pages, look).
- Settings keys: `hide_pages` (page ids); goals keep `tierN_amount`, `tierN_type` (also `zone_free_shipping`), `tierN_value`, `tierN_label`. `tierN_gift` is only the settings screen's search box and is saved into `tierN_value`.
- Shortcode `[paga_cart text="" total="yes"]`; fragment `span.paga-cart-total`.
- The `sc_*` endpoints also write WooCommerce's cart cookies, so other tabs see the change.
- Templates: `sidecart/drawer.php`, `sidecart/contents.php` (keep the root `div.pagapress-sc__contents`), `sidecart/rewards-bar.php`, `sidecart/embed.php`, `sidecart/break-out.php`, `sidecart/buy-now.php`.
- Pure class `FastCheckoutRules` (embed URL, embed / buy-now / break-out / skip-cart decisions; unit-tested). WordPress glue: `FastCheckout`.
- Embed postMessage protocol (same origin only): `{type:'pagapress-embed', action:'ready'|'escape'|'leave'|'unload', url?}`. DOM event `pagapress:sidecart-checkout`.
- JS API: `PagaPress.sidecart.open()`, `.close()`, `.refresh()`, `.openCheckout()`, `.showCart()`; DOM events `pagapress:sidecart-open`, `pagapress:sidecart-close`, `pagapress:sidecart-rendered`. Other modules can dispatch a cancelable `pagapress:apply-fragments` (`detail.fragments`) to let the drawer apply fragments with focus preservation.

### Hooks

| Hook | Type | Args | Purpose |
|---|---|---|---|
| `pagapress_sidecart_active` | filter | `bool $on, string $page_type` | Use the drawer on this page. |
| `pagapress_sidecart_contents_vars` | filter | `array $vars` | Template variables of the contents. |
| `pagapress_sidecart_item_qty_locked` | filter | `bool $locked, array $cart_item` | Show a fixed quantity instead of the stepper (bumps and gifts use it). |
| `pagapress_sidecart_item_removable` | filter | `bool $removable, array $cart_item` | Hide/deny the remove button. |
| `pagapress_sidecart_recommendation_ids` | filter | `int[] $ids, int[] $cart_ids` | Final recommendation list. |
| `pagapress_sidecart_reward_tiers` | filter | `array $tiers` | Tiers before normalization (`index, amount, type, value, label`). |
| `pagapress_sidecart_zone_minimum` | filter | `$min_amount, WC_Shipping_Method $method` | Minimum of a zone's "Free shipping" as the bar uses it. |
| `pagapress_sidecart_rewards_amount` | filter | `float $amount, WC_Cart $cart` | Qualifying amount. |
| `pagapress_sidecart_rewards_view` | filter | `array $state, string $context` | Bar view model (`drawer` / `page`). |
| `pagapress_sidecart_percents_off` | filter | `float[] $percents, WC_Cart $cart` | Percentages off everything, used for the amount still to spend. |
| `pagapress_sidecart_reward_discount` | filter | `float $amount, array $tier, WC_Cart $cart` | Discount fee amount. |
| `pagapress_sidecart_free_shipping_excluded_methods` | filter | `string[] $method_ids` | Methods never made free (default `local_pickup`, `pickup_location`). |
| `pagapress_sidecart_eligible_gifts` | filter | `array $tier_index_to_product_id, WC_Cart $cart` | Gifts to keep in the cart. |
| `pagapress_sidecart_gift_added` | action | `string $cart_key, int $product_id, int $tier_index` | After a gift line is added. |
| `pagapress_sidecart_checkout_mode` | filter | `string $mode` | `page` or `drawer`. |
| `pagapress_sidecart_embed_frame_ancestors` | filter | `string $value` | CSP `frame-ancestors` for the embed (default `'self'`; `''` sends none). |
| `pagapress_sidecart_buy_now_types` | filter | `string[] $types, WC_Product` | Product types with Buy now (default simple, variable). |
| `pagapress_sidecart_show_buy_now` | filter | `bool, WC_Product` | Show Buy now for this product. |
| `pagapress_sidecart_buy_now_empty_cart` | filter | `bool, int $product_id` | Empty the cart before Buy now (when the option is on). |
| `pagapress_sidecart_buy_now_redirect` | filter | `string $url, WC_Product` | Where Buy now goes (default checkout). |
| `pagapress_sidecart_skip_cart` | filter | `bool $skip` | Redirect the cart page to checkout. |
| `pagapress_sidecart_embed_before_content` / `pagapress_sidecart_embed_after_content` | action | none | Around the embedded checkout content. |

Uses `pagapress_bumps_for_slot` (`side_cart`) when the Order bumps module is active; without it the drawer simply has no bump area.
