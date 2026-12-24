# Affiliates (`affiliates`)

A built-in affiliate program: link and coupon attribution that survives full-page caching and the Checkout block,
commissions resolved per order line, a hold period, proportional refund reversal (taken back from later payouts when already paid), payouts
(PayPal mass-pay CSV or store credit) and an affiliate dashboard in My Account. **Off by default**: enable it
under Paga → Modules. Block checkout support: **full**.

Admin: **Paga → Affiliates** (in the *Grow revenue* group) (tabs *Affiliates*, *Commissions*, *Rules*, *Payouts*, *Reports*, *Settings*), the
*Affiliates* tab on the product edit screen, the commission fields on product categories, and an *Affiliate*
box on every order (classic and HPOS order screens).

## For store owners

### How attribution works
* **Links.** `https://shop.example/any-page/?ref=SLUG` (the parameter name is configurable, and numeric affiliate
  IDs can be allowed) or the pretty `https://shop.example/ref/SLUG/` (optional `?to=/path/` target, same site only;
  `utm_*` and `sub` are passed through).
  * `?ref=` links: a tiny script (about 1.5 KB) runs on every front-end page while the module is enabled. It
    posts the visit to the uncached endpoint `/?wc-ajax=pagapress_aff_visit`, which records it and sets the
    first-party cookie `pagapress_aff`. The cookie is HMAC-signed, HttpOnly, SameSite=Lax and Secure on HTTPS. This
    works on HTML served from WP Super Cache, WP Rocket, Cloudflare and similar caches. The script carries
    `data-no-optimize`, `data-no-defer`, `data-cfasync="false"` and `nowprocket`, so JS optimizers leave it alone.
  * `/ref/SLUG/` links: an uncached 302 that sets the cookie server-side. No JavaScript is needed, so this is
    the best format for email, social and QR codes.
  * **CDN note:** make sure `/?wc-ajax=pagapress_aff_visit` and `/ref/*` bypass the CDN cache (POST requests and
    302 responses normally do).
* **Coupons.** Any WooCommerce coupon can belong to an affiliate (coupon meta `_pagapress_affiliate_id`). Link one
  on the affiliate's edit screen. A new code there is created with the default affiliate discount. You can also
  turn on "Make a coupon for each approved affiliate". That always makes a new coupon: when the code is taken, the
  affiliate's number is added (`ANNA-12`).
  * Coupon attribution needs no cookie, so it works across devices and without consent.
  * When an order has both an affiliate coupon and a link cookie, the **coupon wins by default** (setting).
  * **Auto-apply:** visitors who arrived through an affiliate's link get that affiliate's auto-apply coupon added
    once, as soon as their cart has items. This works on classic pages and the Store API.
* **First or last click.** Default: first. A valid cookie is never overwritten by another affiliate's link.
  * Cookie lifetime defaults to 30 days.
  * Refreshes by the same affiliate within 30 minutes are not counted twice.
* **Frozen at order creation**, never at page render. One idempotent function runs on these hooks:
  * Classic checkout: `woocommerce_checkout_update_order_meta` and `woocommerce_checkout_order_created`.
  * Checkout block / Store API: `woocommerce_store_api_checkout_update_order_meta` (draft; can still change) and
    `woocommerce_store_api_checkout_order_processed` (final).
* The result is stored in order meta `_pagapress_affiliate` as `{affiliate_id, medium: link|coupon|renewal|manual,
  visit_id, coupon, flags[], source, final, at}`. It is shown in the *Affiliate* box on the order screen, where an
  admin can also assign or reassign an unpaid order.

### Why was nobody credited?
An order placed without an affiliate keeps one short code (meta `_pagapress_affiliate_reason`), shown in words in
the order's *Affiliate* box:

| Code | Meaning |
|---|---|
| `none` | No affiliate link or affiliate coupon was used. |
| `coupon` | No link was used, and the order's coupon belongs to no affiliate. |
| `expired` | The link cookie was older than the lifetime set now. A cookie the browser already dropped cannot be seen. |
| `consent` | A consent tool answered and the shopper had not accepted, so a link visit could not be remembered. |
| `inactive` | The affiliate of the link or coupon is not active. |
| `own` | The affiliate's own purchase, refused by the self-referral setting. |

It is worked out from what the checkout request already carries, on the classic checkout and the Checkout block,
and can never stop an order. Orders placed earlier show "No affiliate" without a reason.

### Status line and "Test my link"
The Affiliates and Settings tabs say how many affiliates are active and how many applications wait (a warning after
7 days), and warn when consent is required but no consent plugin is found. *Test my link* opens the shop through the
first active affiliate's link in a new tab. Back on the screen, Paga looks for a visit from your computer and says
whether it was counted. A counted test is a real visit: it shows in that affiliate's figures.

### Commissions
Commissions are computed per order line on the **line subtotal after discounts, excluding tax and shipping**.
Tax and shipping can be included (settings). Fees, such as reward discounts, are never commissionable. Rates
are a percentage of the price or a fixed amount for each item; a fixed amount never exceeds the line amount.

Resolution order per line. The first match wins (the *Rules* tab lists it too, and asks only for what the chosen kind
of rule needs):

1. **Exclusion.** A product, variation or category marked "No commission" is a hard stop: 0 commission, even if
   an affiliate rule exists.
2. **Affiliate + product.** The exact variation first, then the parent product.
3. **Affiliate + category.** Ties are broken by the deepest category, then the rule priority, then the
   highest commission (or lowest, set in Settings), then the lowest rule id. Never alphabetical.
4. **Affiliate.** The override on the affiliate, or an *Affiliate* rule.
5. **Group.** The affiliate's group rate.
6. **Product.** The product's *Affiliates* tab or a *Product* rule.
7. **Category.** The category's rate fields or a *Category* rule, with the same tie-break as step 3.
8. **Global.** The default in Settings: 10 %.

Rules can be limited to *all orders*, *the first order of a customer* or *subscription renewals*.

The matched rule and rate of every line are stored with the commission, in `referral_lines` and
`rule_snapshot`. Later rule edits never change historical commissions.

### Commission life cycle
| Status | Meaning |
|---|---|
| `pending` | Created when the order is placed. The **hold period** starts when the order is paid (default 30 days, overridable per group). |
| `approved` | Payable. Set by the hourly Action Scheduler job `pagapress_affiliates_approve` (group `pagapress`) once the order is still processing/completed and the hold is over, or set manually. |
| `flagged` (shown as *To check*) | Fraud check hit, or marked by an admin. **Never approved automatically**. *Show those to check* on the Commissions tab lists them. |
| `paid` | Included in a payout that was marked paid. Never changed afterwards. |
| `void` (shown as *Cancelled*) | Fully refunded, cancelled or failed order. If a cancelled or failed order is paid after all, the commission goes back to `pending` (or `flagged`) with a new hold period. |
| `rejected` | Rejected by an admin. |

### Refunds
Refunds are hooked on `woocommerce_create_refund`, `woocommerce_refund_created` and `woocommerce_order_refunded`.
These hooks, and those for order statuses, also run while the tool is off and in safe mode.
Each one is idempotent: the adjustments ledger is unique per (refund id, commission).

* **Partial refund with items:** for each refunded line, commission × refunded qty / qty. When the quantity is 0,
  commission × refunded amount / line amount is used instead.
* **Amount-only refund:** every line × refund / order total.
* **Full refund, or a cancelled / failed / refunded order:** the commission becomes `void`.
* **Already paid** (or on a payout list): the paid commission is not touched. A negative `clawback`
  adjustment is written instead and netted from the next payout. A negative balance carries forward. If a cancelled order is completed after all, what was
  taken back for the cancellation is given back once; what was taken back for refunds stays.

### Fraud protection (all free)
* **Self-referral.** Matches on the same customer account, the same billing email (normalised: `+tags` and
  Gmail dots are ignored) or the same billing address as the affiliate. The affiliate using their own coupon is
  included. Setting: *flag* (default) or *reject* (no commission; an order note explains why).
* **Visits:**
  * Bots and crawlers are ignored. The detector reuses the Cart recovery bot list when that module's code is
    present.
  * The affiliate's own visits are ignored when they are logged in.
  * Visits are rate-limited per hashed IP (default 30 per minute).
  * Same-origin check on the visit endpoint.
* Optional: flag coupon orders without any referral visit.

### Payouts (Payouts tab)
1. **Make a payout list** (`payout_batches`). Choose how to pay and a minimum (default 50). Every affiliate whose net balance is at or
   above the minimum is included. Net balance = approved unpaid commissions + open clawbacks + manual
   adjustments.
   * Affiliates who are not active (suspended, rejected, waiting) are left out. When they have a balance, a tick box
     adds them.
   * One currency per list. When orders were paid in another currency, a second box chooses it. Store credit is only
     possible in the shop's own currency.
   * Before the list is made, the order of every commission on it is looked at again: refunds and cancellations made
     while Paga was off are taken off first. The same happens before a commission is approved.
   * Included rows are locked (`payout_id`) inside one DB transaction, so nothing can be paid twice.
2. **PayPal / bank transfer or other:** *Download the file*, a CSV. PayPal Payouts / Mass Pay format with no header row: `email, amount,
   currency, unique id (pagapress-aff-{payout id}), note`. Cells are protected against spreadsheet formulas. Then
   *Mark as paid* (also available after the download).
   * Single payouts, also from different lists, can be ticked and marked paid together.
   * *Did not go through* on one payout takes it off the list; its commissions can go on the next one.
   * An open payout shows what the affiliate wrote under *How should we pay you?* and how long ago it was changed
     (amber for two weeks). Check a recent change before paying: it can mean a stolen login.
3. **Store credit:** issues one `fixed_cart` coupon per payout and marks it paid immediately.
   * The coupon is single use and restricted to the affiliate's email, with an optional expiry.
   * Its code is deterministic per payout (`AFFCREDIT-{id}-{hash}`), so re-running never creates a second
     coupon.

### Affiliate side
* **Registration:** the `[pagapress_affiliate_register]` shortcode, or My Account → **Affiliate**. The form has:
  * Payout email, website and promotion method.
  * A required terms checkbox. The terms version and acceptance time are stored.
  * A honeypot field.
  * Guests can apply too (this creates a customer account; setting).
* **Approval:** manual (default) or automatic. Emails, sent with your WooCommerce email template:
  * Application received (plus a notice to the admin).
  * Approved (with the link and coupon), or rejected.
  * Commission approved.
  * Payout sent (with the store-credit code).
* **Dashboard (My Account → Affiliate):**
  * Rendered in the browser from the uncached REST endpoint `GET /wp-json/pagapress/v1/affiliate/me`, which is
    scoped to the logged-in user and sends `Cache-Control: no-store`. Page caches can never show stale or
    someone else's data.
  * Shows the referral link and short link with copy buttons, and a link generator for any store URL (optional
    campaign → `utm_campaign`, sub ID → `sub`).
  * Shows coupon codes, clicks, conversions, and earnings: pending, approved (unpaid) and paid.
  * Shows each commission with order number, date, order total, amount and state, and after a refund or
    cancellation what was taken back and why. Bonuses and corrections are listed without the shop's note.
  * Has a *How should we pay you?* box (500 characters) and a PayPal email box (`POST` to the same endpoint,
    `payment_details` or `payout_email`). The text is kept in user meta `pagapress_aff_payment` with the date of the
    last change (the old text is not kept). It is shown only to users who can manage the shop, and is never put in
    emails, logs or payout files.
  * Affiliates never see customer names, emails or addresses.

### Reports
Reports are built from the daily summary table `pagapress_aff_stats_daily`: clicks, conversions, conversion rate,
referred revenue, commissions, top affiliates, and a per-day view. Unlike **Paga → Reports**, they count every commission that is not void or rejected, on the day the order was placed, so orders still waiting for payment are included. Live visit tables are never scanned. The daily
job `pagapress_affiliates_daily` (group `pagapress`) rolls up visits and commissions, then deletes raw visits older than
the retention period (default 90 days). *Count again now* runs the job on demand.

### Privacy
* **IPs and user agents:** stored only as keyed HMAC hashes (site secret `pagapress_aff_secret`, not autoloaded).
* **Raw visits:** kept for 90 days by default, then aggregated.
* **Consent mode** (*Only after the visitor accepts cookies*):
  * Without consent, the visit is not recorded and no cookie is set. The script keeps the referral in
    `sessionStorage` and sends it when the WP Consent API fires `wp_listen_for_consent_change` with the chosen
    category set to `allow`.
  * Server side, it checks `wp_has_consent( $category )` (WP Consent API), or the `wp_has_consent` filter used by
    consent plugins.
  * Coupon attribution keeps working without consent.
* **Personal data:** a WordPress personal-data exporter and eraser for affiliates, including the payment text. Both also work while the tool is switched off, and after the affiliate's account was deleted (they are then found by their payout email; deleting an account suspends the affiliate). The eraser anonymises the
  profile, unlinks coupons and deletes visits. Commission and payout rows are kept as financial records.
* **Privacy policy:** suggested privacy policy text is registered.

## Data model
Tables use the prefix `{$wpdb->prefix}pagapress_aff_`. Money is stored as DECIMAL(19,4) plus a currency column;
datetimes are UTC.

| Table | Contents |
|---|---|
| `affiliates` | Affiliate profiles (slug, status, group, rate override, payout email, terms). |
| `groups` | Affiliate groups (rate, hold days). |
| `rules` | Commission rules. |
| `visits` | Raw visits. Pruned after the retention period. |
| `stats_daily` | Daily rollup for reports. |
| `referrals` | One commission per order + affiliate. |
| `referral_lines` | Per-line base, rule, rate, commission and reversed amount. |
| `adjustments` | Append-only ledger. Unique `(wc_refund_id, referral_id)`. |
| `payout_batches` | Payout lists. |
| `payouts` | One payout per affiliate per list. |

The pure, unit-tested classes are:
* `CommissionResolver`: resolution and amounts.
* `RefundMath`: proration.
* `ReferralStatus`: state machine and hold rules.
* `CookieToken`: signed cookie.
* `Fraud`: self-referral and hashes.
* `PayoutMath`: balances, threshold, CSV and credit codes.

## Hooks

### Actions
| Hook | Args | When |
|---|---|---|
| `pagapress_affiliates_booted` | `$services` | Module booted. |
| `pagapress_affiliates_visit_recorded` | `$visit_id, $affiliate, $data` | A referral visit was stored (JS or pretty link). |
| `pagapress_affiliates_order_attributed` | `$order, $attribution` | Attribution became final on an order. |
| `pagapress_affiliates_referral_created` | `$referral_id, $order, $affiliate, $calc` | Commission row created. |
| `pagapress_affiliates_referral_status_changed` | `$referral_id, $from, $to, $actor` | Any commission status change (`system` or `admin`). |
| `pagapress_affiliates_adjustment_created` | `$adjustment_id, $referral, $type, $amount` | Refund reversal or clawback written. |
| `pagapress_affiliates_payout_batch_created` | `$batch_id, $method, $result` | A payout list was made (rows locked). |
| `pagapress_affiliates_payout_paid` | `$payout_id, $payout` | A payout was marked paid. |
| `pagapress_affiliates_payout_failed` | `$payout_id, $payout` | A payout was marked failed (rows unlocked). |
| `pagapress_affiliates_affiliate_registered` | `$affiliate_id, $affiliate` | New application. |
| `pagapress_affiliates_affiliate_status_changed` | `$affiliate_id, $status, $affiliate` | Approved / rejected / suspended. |
| `pagapress_affiliates_payout_email_updated` | `$affiliate_id, $email` | Affiliate changed their payout email. |
| `pagapress_affiliates_payment_details_updated` | `$affiliate_id` | Affiliate changed how to pay them (the text is not passed). |
| `pagapress_affiliates_rules_changed` | — | A rule was added or deleted in the admin. |
| `pagapress_affiliates_daily_done` | — | Daily rollup and retention finished. |
| `pagapress_affiliates_erased` | `$affiliate_id` | Personal-data eraser ran. |
| `pagapress_affiliates_approve` / `pagapress_affiliates_daily` | — | Action Scheduler jobs (group `pagapress`). |

### Filters
| Hook | Value, args | Purpose |
|---|---|---|
| `pagapress_affiliates_cookie_name` | `'pagapress_aff'` | Rename the cookie (e.g. a host-required prefix). |
| `pagapress_affiliates_client_ip` | `$ip` | Proxy-aware client IP. |
| `pagapress_affiliates_is_bot` | `$bool, $user_agent` | Bot detection. |
| `pagapress_affiliates_resolve_ref` | `$affiliate\|null, $ref` | Custom ref → affiliate mapping. |
| `pagapress_affiliates_visit_allowed` | `true, $affiliate, $data` | Veto a visit (e.g. a blocked referrer domain). |
| `pagapress_affiliates_has_consent` | `$bool` | Final say on tracking consent. |
| `pagapress_affiliates_redirect_url` | `$url, $ref` | Target of `/ref/SLUG/`. |
| `pagapress_affiliates_auto_apply_coupon` | `$code, $affiliate` | Coupon auto-applied for referred visitors. |
| `pagapress_affiliates_attribution` | `$chosen\|null, $order, $candidates, $source` | Override link/coupon choice. |
| `pagapress_affiliates_fraud_flags` | `$flags, $order, $affiliate, $chosen` | Add or remove fraud flags. |
| `pagapress_affiliates_line_base` | `$base, $item, $order` | Commissionable amount of a line. |
| `pagapress_affiliates_commission_rules` | `$rules, $order, $affiliate` | Add or replace rules before resolution. |
| `pagapress_affiliates_commission` | `$calc, $order, $affiliate` | Final per-line result (`lines`, `base`, `amount`). |
| `pagapress_affiliates_hold_days` | `$days, $referral, $order` | Hold period per commission. |
| `pagapress_affiliates_paid_statuses` | `['processing','completed']` | Order statuses that count as paid for approval. |
| `pagapress_affiliates_refund_reversal` | `$math, $referral, $order, $refund` | Adjust a refund reversal. |
| `pagapress_affiliates_payout_csv_rows` | `$rows, $batch_id` | CSV rows (e.g. add a header or columns). |
| `pagapress_affiliates_store_credit_coupon` | `$coupon, $payout, $affiliate` | Customise the store-credit coupon before saving. |
| `pagapress_affiliates_portal_data` | `$data, $affiliate` | REST data of the affiliate dashboard. |
| `pagapress_affiliates_email` | `$email, $type, $affiliate` | `{to, subject, heading, body, enabled}` for `application_received`, `admin_application`, `approved`, `rejected`, `commission_approved`, `payout_sent`. |

### Events (`PagaPress\Events::track`)
* `affiliate_visit`: `object_id` = affiliate id, `visit_id`.
* `affiliate_conversion`: `value` = order total, `order_id`, `object_id` = affiliate id, `medium`.

### Templates (theme-overridable)
`affiliates/register.php` and `affiliates/dashboard.php` (the shell; the data is rendered by
`assets/js/affiliates/portal.js`).

## Limitations / roadmap
* Payouts are CSV, manual or store credit only. There is no PayPal Payouts API or Stripe Connect automation yet.
* There are no lifetime (customer-linked) commissions, tiers, MLM or creatives yet.
* There is no belt-and-braces Store API `extensionData` copy of the visit token. Attribution relies on the cookie
  or the coupon.
* Refund reversal emails to affiliates are not sent; affiliates see what was taken back in their dashboard.
* Subscriptions: renewals inherit the parent's affiliate through `wcs_renewal_order_created` when WooCommerce
  Subscriptions is active. This was not tested live because Subscriptions is not installed on the dev stack.
