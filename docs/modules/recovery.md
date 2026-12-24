# Cart recovery (`recovery`)

Cart abandonment recovery that lives entirely inside WordPress: capture on classic and block checkout, a reliable
email (and optional SMS) sequence, unique coupons, an exact-cart recovery link and honest stats with a control
group ("holdout"). Block checkout support: **full**.

Admin: **Paga → Cart recovery** (tabs *Overview*, *Carts*, *Emails*, *Health*, *Settings*).

## For store owners

### The settings screen
A status line comes first: **On** ("Reminders go out. The first one is sent 1 hour 15 minutes after a cart is
left."), or a warning with a link when every email is switched off, the scheduler is late, or the last message
could not be sent. Open sections: *Which carts are saved*, *Consent*, *Reminders*, *When a payment does not go
through*, *Coupon in the reminders*,
*Email look*. Folded: *Email popup*, *Text messages (Twilio)*, *Tell me about big carts*, *Who gets no reminders*,
*Spam protection*, *Timing details*, *Carts without an email*, *Connect other tools (webhooks)*. Settings that
depend on a switch or a choice only show when it is on.

### Carts list and cart page
One *Status* column: Shopping, Abandoned, Ordered, Recovered, Not recovered, Unsubscribed, Blocked or No email yet,
with a line such as "2 of 3 emails sent, next in 5 hours".

**Copy recovery link** (cart page, only for carts that can still be recovered) makes a new link with its own expiry
(the "links expire" setting). Links already emailed keep working. A copied link never signs anybody in and is not
counted as an email click. Shop staff who open it get the items in their own cart and the shopper's row is not
touched.

### When a payment does not go through
Switch on *Email shoppers whose order was not paid*. When a card is refused, or the shopper never comes back from the
payment page, one email goes out after 30 minutes (your choice) with a button that opens the same order to pay for it.
* Only for orders made at your checkout in the last day, and never twice.
* Not when they paid or ordered again, when a product is sold out, or when they unsubscribed.
* Card testers: no emails when more than 5 addresses fail from one IP address in a day, and at most 50 emails an hour.
* WooCommerce sends its own "Failed order" notice at once, without a link to pay. The settings link to where you can
  switch that off. With "Hold stock" on, WooCommerce cancels unpaid orders after that time: choose fewer minutes.
* The Overview tab says how many were sent and what was paid afterwards. A test goes out from the Health tab
  ("Order not paid").
* Tags: `{first_name}`, `{order_number}`, `{order_total}`, `{order_items}`, `{pay_button}`, `{pay_link}`, `{store_name}`.

### Answers to text messages
Who answers STOP (or UNSUBSCRIBE, CANCEL, END, QUIT…) gets no more texts; START allows them again. Emails go on, they
have their own unsubscribe link. To let your shop know at once, open your number in Twilio and enter the address shown
under the sender number as the webhook for incoming messages. Without it, the shop learns of it when Twilio refuses the
next text.

### How a cart moves
Internal statuses: `anonymous` (no email yet, only if enabled) → `active` (contact known) → `abandoned` (idle for N minutes, default 15)
→ `recovered` (ordered after clicking a recovery link) / `converted` (ordered without a click) / `lost` (sequence
finished + N days) / `unsubscribed`. Bot-shield hits get `blocked` and are never emailed. Anonymous and blocked
carts are never counted in statistics.

* **Capture**: every cart change is tracked server-side from WooCommerce cart hooks, so any add-to-cart button
  (AJAX, page builders, ACF, custom code) works. The email is picked up while the shopper types it at checkout
  (one debounced request, only when something changed), from the block checkout's Store API customer update, and
  automatically for logged-in customers.
* **Never emails after a purchase**: *any* order (pending, on-hold, processing, custom statuses…) for the same
  session, customer or email closes the cart. Right before every message the live order table is checked again
  (orders since the shopper was last active, and at least the last 72 h), together with unsubscribes and consent. Block checkout drafts and
  subscription renewals are ignored.
* **Never out of the blue**: a reminder that is more than two days late (the tool or the scheduler was off) is not sent,
  and ends the sequence of that cart. *Send next now* still works.
* **One sequence per person**: when the same email address leaves a second cart, on another device for example, the
  newer cart goes on where the older one was, and the older one gets no more emails.
* **Coming back**: a cart that is `lost` stays so. When its shopper changes the cart, a new one starts, with its own
  sequence.
* **Reliable sending**: one Action Scheduler job every 5 minutes (group `pagapress`) plus one daily cleanup job. 50
  carts per batch, per-cart lock, each (cart, step, channel) can only be sent once. A failed message is retried
  twice (after 15 and 60 minutes), then marked failed and the sequence stops. If the scheduler has not run for
  30 minutes a notice explains how to add a server cron.
* **Sequence**: up to 5 steps (default 1 h, 24 h, 72 h with a coupon on the last). Edit on the *Emails* tab.
  Each email has a **live preview** beside the form (sample cart, your WooCommerce email template, desktop or phone
  width) that updates as you type, and **starter templates** (friendly reminder, cart is waiting, discount, last
  chance, personal note) that fill the subject, heading and text. Nothing is saved until you save.
  Each step: delay, subject, preheader, heading, text, coupon toggle, optional SMS. The text uses WordPress's own
  editor (Visual and Code); the buttons above it insert a merge tag at the cursor in both. Preview and test email
  use what is in the editor now. A text that was not changed is saved exactly as it was (the Visual editor would
  otherwise rewrite hand-made HTML).
  Merge tags: `{first_name} {cart_items} {cart_total} {recovery_link} {coupon_code} {coupon_expiry} {store_name}
  {unsubscribe_link} {checkout_button}` and `{if_coupon}…{/if_coupon}` / `{if_no_coupon}…{/if_no_coupon}`.
  Emails use your WooCommerce template, From name/address and tax display (incl./excl.), in the shopper's language,
  and read right to left when the language they are written in does. A standard email that you did not change is sent
  in the words of the shopper's language; your own words need WPML or Polylang to be translated.
  Steps keep their slot when you save, so carts already in the sequence get the next email they were waiting for.
  A step with no subject or no `{recovery_link}` / `{checkout_button}` is switched off on save (its text is kept).
  Emails always go out in step order; a step set earlier than the one before it is sent after it, with a warning.
* **Coupons**: created only when a coupon step is actually sent; unique, single use, locked to the shopper's email,
  expiring, optional minimum spend / free shipping / individual use. One coupon per email per N days (default 30);
  carts that already use a coupon never get one (automatic discounts do not count). Applied automatically by the recovery link. Expired unused
  recovery coupons are deleted daily.
* **Recovery link**: restores the exact cart (variations, add-on data, coupons) into the shopper's current cart
  without removing what is already there (a line already in the cart is raised to the saved quantity, never doubled), prefills email/name/phone and opens
  checkout with `utm_source=pagapress&utm_medium=email&utm_campaign=recovery&utm_content=step{n}`. Unavailable items are
  skipped with a notice. Links expire (default 14 days). Optional passwordless login (off by default) only for the
  cart owner's own customer account, never staff, first click only.
* **Bot & spam shield** (always on): honeypot, minimum time on page, crawler user agents incl. Google
  `Storebot-Google`, Google Merchant checkout addresses (`storebotmail.joonix.net`), disposable domains, syntax check,
  optional MX check, per-IP rate limit, email/domain/country blocklists, inline "Did you mean …@gmail.com?" fix.
* **Rules**: minimum cart total, exclude roles / products / categories, include-only categories.
* **Control group** (holdout): X % of eligible carts get no messages. The stats header compares the purchase rate of eligible carts
  outside the holdout with the holdout group ("incremental uplift"), shown once the holdout has at least 10 carts.
  Ineligible carts (no email, below the minimum, excluded) are in neither group. The recovery rate is recovered carts
  divided by carts that were actually emailed. All figures count the carts abandoned in the chosen range, in site time.
* **Overview tab**: those figures for the last 7, 30 or 90 days with the change against the period before, then
  results per email (sent, clicked, recovered, revenue; a recovered order counts for the last email clicked), the
  most abandoned products, and why carts were not emailed (cart rules, control group, emails skipped when due). The
  **Carts** tab is the list with filters, search and bulk actions.
* **"Don't save my cart"** (notice mode, both checkouts): a link at the end of the notice under the email field. It
  deletes what was saved for this visitor (also the rows of the signed-in account), stops every kind of capture,
  popup included, for as long as WooCommerce's cart cookie lives, and offers *Undo*. The order is never touched.
  In checkbox mode nothing changes: not ticking the box already does this.
* **Privacy**: consent modes *notice* (default), *checkbox* (nothing that identifies the shopper is stored until ticked: the bot shield
  still applies, but a rejected address is not listed among the blocked carts) or *none*. Consent time,
  source and a text-version hash are stored per cart. IPs are stored only as salted hashes. Data is deleted after
  90 days (configurable). WordPress privacy export/erase is supported. On erase, only a keyed hash of the email
  stays on the opt-out list, so the person is never emailed again. Every email has RFC 8058 one-click
  `List-Unsubscribe` headers and an unsubscribe link that stops all channels, also while the tool is off. The suggested privacy-policy text
  appears under Settings → Privacy.
* **SMS (Twilio)**: requires the shopper's SMS consent checkbox. Max 1 SMS per cart, deferred out of quiet hours
  (store timezone).
* **Owner alert**: email when a cart above a threshold is abandoned.
* **Health tab**: first row **Last problem** (the latest message of the last 30 days that could not be sent: when,
  the reason in plain words with addresses, keys and links removed, and a link to the cart; "None" otherwise), then
  last cart saved / scheduler run / message sent, waiting, sent, could not be sent (links to those carts), not sent
  on purpose and do-not-email counts, "Send what is due now", "Send a test email", SPF/DMARC lookup of the From domain, webhook signing secret.

### Server cron (recommended on low-traffic sites)
```
*/5 * * * * wget -q -O - https://example.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1
# or
*/5 * * * * cd /path/to/wordpress && wp action-scheduler run --group=pagapress --quiet
```

## For developers

### Data
| Table | Purpose |
|---|---|
| `{prefix}pagapress_carts` | One row per tracked cart (status machine, contents JSON, totals, consent, `next_step`/`next_send_gmt`, `holdout`, order attribution) |
| `{prefix}pagapress_cart_messages` | Message log, UNIQUE (`cart_id`,`step`,`channel`). Status `scheduled/sent/failed/skipped/clicked/opened`. Per-message token hash. Step 0 / channel `link` = cart-level link used by webhooks |
| `{prefix}pagapress_suppressions` | Opt-outs: keyed hash (+ readable value until erased), type `email/phone/sms` (`sms`: answered STOP, only texts stop), reason |

Options (not autoloaded): `pagapress_rc_secret`, `pagapress_rc_last_run`, `pagapress_rc_last_send`, `pagapress_rc_last_capture`, `pagapress_rc_installed`.
Order meta: `_pagapress_recovered_cart` (recovered cart id), `_pagapress_rc_cart` (matched cart id). Coupon meta: `_pagapress_recovery_coupon`.
Events (`PagaPress\Events::track`): `email_captured`, `cart_abandoned`, `recovery_email_sent` (prop `channel`), `recovery_click`, `cart_recovered` (value = order total).

### Endpoints
* Front: `wc-ajax=pagapress_rc_capture` (nonce `pagapress-front`): `email, phone, first_name, last_name, consent, sms_consent, hp, t, source`. Returns `{stored, suggestion, retry}`.
* Front: `wc-ajax=pagapress_rc_optout` (same nonce): `undo=1` reverses. Sets the session value and the cookie
  `pagapress_rc_optout` (the cached page stays the same; the browser decides what to show).
* Links: `/?pagapress_rc={token}&s={step}` (a copied link is `m_{cart}_{expires}_{signature}` with `s=0`), `/?pagapress_unsub={cart_id}.{signature}` (GET confirm page, POST one-click).
* Admin AJAX: `pagapress_rc_copy_link` (nonce `pagapress_rc_link_{id}`, `manage_woocommerce`).
* Carts list: `&failed=1` shows carts with a message that could not be sent.
* REST (`manage_woocommerce`): `GET pagapress/v1/recovery/carts?status=&search=&after=&before=&page=&per_page=`, `GET|DELETE pagapress/v1/recovery/carts/{id}`.
* REST, for Twilio: `POST pagapress/v1/sms/incoming`. Accepted only with a valid `X-Twilio-Signature` and your account SID.

### Webhooks
POST JSON `{event, id, timestamp, site, data}` for `cart.abandoned` (includes `recovery_url`), `cart.recovered`,
`cart.lost`, `message.sent` (includes `recovery_url`, `coupon_code`). Headers `X-PagaPress-Event`, `X-PagaPress-Timestamp`,
`X-PagaPress-Signature: sha256=hex(HMAC-SHA256(secret, timestamp + "." + body))`. Sent non-blocking with a 3 s timeout.

### Actions
| Hook | Args |
|---|---|
| `pagapress_recovery_booted` | `Services $services` |
| `pagapress_recovery_email_captured` | `array $cart` |
| `pagapress_recovery_status_changed` | `int $cart_id, string $from, string $to, array $cart` |
| `pagapress_recovery_cart_abandoned` | `array $cart, string $recovery_url` (first abandonment only) |
| `pagapress_recovery_message_sent` | `array $cart, int $step, string $channel, string $recovery_url` |
| `pagapress_recovery_link_clicked` | `array $cart, int $step` |
| `pagapress_recovery_cart_restored` | `array $cart, string[] $skipped_items` |
| `pagapress_recovery_cart_recovered` | `array $cart, WC_Order $order` |
| `pagapress_recovery_cart_converted` | `array $cart, WC_Order $order` |
| `pagapress_recovery_cart_lost` | `array $cart` |
| `pagapress_recovery_unsubscribed` | `array $cart, string $reason` |
| `pagapress_recovery_dispatched` | — (after every dispatcher run) |
| `pagapress_recovery_sequence_saved` | `array $steps` |
| `pagapress_recovery_webhook_sent` | `string $event, array $payload, string[] $urls` |
| `pagapress_recovery_payment_reminder_sent` | `WC_Order $order` |
| `pagapress_recovery_sms_stopped` / `pagapress_recovery_sms_started` | `string $phone` ("+" and digits) |

### Filters
| Hook | Value / args |
|---|---|
| `pagapress_recovery_before_send` | `bool $send, array $cart, int $step, string $channel, array $step_config`. Return false to cancel (logged as skipped `filtered`) |
| `pagapress_recovery_channels` | `ChannelInterface[] $channels, Services $s`. Add channels (WhatsApp, push…) |
| `pagapress_recovery_sms_provider` | `?SmsProviderInterface $provider, Services $s`. Swap Twilio for another gateway |
| `pagapress_recovery_sms_body` / `pagapress_recovery_sms_max_per_cart` | SMS text / cap (default 1) |
| `pagapress_recovery_steps` / `pagapress_recovery_step` | normalized steps / one step after translation (`$step, $locale`) |
| `pagapress_recovery_locale` | `string $locale, array $cart`: locale used for sending (WPML/Polylang mapping) |
| `pagapress_recovery_capture_locale` | locale stored at capture |
| `pagapress_recovery_merge_tags` | `array $vars, array $cart` |
| `pagapress_recovery_cart_items_html` | `string $html, array $cart, array $items` |
| `pagapress_recovery_email_subject` / `pagapress_recovery_email_html` / `pagapress_recovery_email_headers` | email parts |
| `pagapress_recovery_email_plain_text` | `true, string $to`: false leaves out the plain-text part of an email |
| `pagapress_recovery_link` / `pagapress_recovery_redirect_url` | recovery URL / checkout redirect after restore |
| `pagapress_recovery_restore_item_data` | cart item data passed to `add_to_cart()` on restore |
| `pagapress_recovery_cart_item_data` | extra cart item data kept in the snapshot (must be JSON-safe) |
| `pagapress_recovery_capture_data` | row data before insert/update (`$data, ?array $row, array $contact`) |
| `pagapress_recovery_is_bot` | `bool $is_bot` from the user-agent check |
| `pagapress_recovery_bot_shield_config` / `pagapress_recovery_disposable_domains` | shield config / extra disposable domains |
| `pagapress_recovery_client_ip` | IP used for hashing + rate limiting |
| `pagapress_recovery_ineligible_reason` | `string $reason ('' = eligible), array $cart` |
| `pagapress_recovery_order_counts_as_conversion` | `bool, WC_Order` |
| `pagapress_recovery_coupon` / `pagapress_recovery_coupon_block_reason` | `WC_Coupon` before save / reason to skip a coupon |
| `pagapress_recovery_allow_login` | `bool, WP_User, array $cart` (passwordless login) |
| `pagapress_recovery_webhook_urls` / `pagapress_recovery_webhook_payload` | targets / payload (`$payload, $event`) |
| `pagapress_recovery_too_late` | seconds a reminder may be late (172800) |
| `pagapress_recovery_batch_size` / `pagapress_recovery_time_budget` | dispatcher batch (50) / seconds per run (45) |
| `pagapress_recovery_payment_reminder` | `bool $send, WC_Order $order`: false leaves out the email after a failed payment |
| `pagapress_recovery_payment_reminders_per_hour` / `pagapress_recovery_payment_reminders_per_ip` | limits against card testers (50 / 5) |
| `pagapress_recovery_payment_email_html` | `string $html, array $vars` |

### Templates (theme-overridable under `yourtheme/pagapress/`)
`recovery/popup.php` (capture dialog) and `recovery/unsubscribe.php` (standalone unsubscribe page).

### Pure classes (unit-tested, no WordPress)
`Status` (state machine), `Token` (token hashing, signatures), `Sequence` (normalization, `next_send`, holdout,
quiet hours, retries), `MergeTags` (renderer, item table, button, direction), `BotShield` (bot/spam/typo), `Rules`
(eligibility), `Problem` (mail errors in plain words, cleaned), `Progress` (status line and per-cart wording).
Tests: `tests/unit/Recovery*Test.php`.
