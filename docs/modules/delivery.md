# Delivery & pickup scheduling (`delivery`)

Delivery dates and times with a limit for each, the time you need to prepare, a daily closing hour, holidays and fees, plus pickup places with their own days and hours.
* A place becomes free again when an order is cancelled, refunded, failed or moved to the bin.
* Everything uses your shop's time zone, also when the clocks change and at the end of a month.
* The server checks the date again when the order is placed.
* The date and time are in the order emails.

Checkout block support: **partial**. The block shows two lists, one for the day and one for the time. They follow the cart and the shipping method, and say when no day is free. On the classic checkout you get the full picker.

The module is off by default. Turn it on under **Paga → Modules**.

## For store owners

### Paga → Delivery & pickup → Settings
The line at the top says what the shop does now: the next date a customer can choose, or why none can be chosen, with "See it on my store". It also warns when the theme left the picker out, or the Checkout block has no date fields.

| Section / setting | Meaning |
|---|---|
| **Dates**: Ask for a delivery date / A date is required | Turns delivery dates on. "Required" also covers the pickup date. |
| Delivery days | Weekdays on which you deliver (also for pickup, unless a place has its own opening hours). |
| How soon (number + days or hours) | Time you need between the order and the delivery. Hours count elapsed hours, so they are correct across DST changes. |
| Count working days only | Disabled weekdays and holidays are skipped when counting days (lead time and extra preparation days). |
| Order before | HH:MM. Later orders count from the next day. |
| How far ahead | Size of the booking window (0 = today only). |
| Ask for a date with | Every shipping method except pickup, or only the chosen ones. |
| **Times**: Offer a time / A time is required / Stop offering a time N minutes before it starts | Times come from the "Slots, locations & holidays" tab. Without any, only a date is asked. A started time is always hidden. |
| **Local pickup**: Let pickup customers choose a date | `local_pickup` (classic) and the block's `pickup_location` use your pickup places. |
| **After the order**: Let customers change their date / Until N hours before | See below. Off at first. |
| Send a reminder by email / Send it N days before / Subject / Text | See below. Off at first. |
| **How it looks**: Date picker / Place (classic checkout) | Date buttons grouped by week, or the browser's date field. Before payment, or after the address fields (in the multi-step layout that puts it in the Shipping step). |
| Show places left (and only at N or fewer) | "3 left" next to a time. |
| Show the date in the orders list | Adds a "Delivery / pickup" column (HPOS and legacy). |
| **Fee for a time** (folded) | Name and tax status of the fee line. |
| **Limits** (folded): Deliveries a day / Ask on the Checkout block too | 0 = no limit. The block fields need WooCommerce 8.9+; without them the block asks for no date and refuses no order for lacking one. |

### Extra preparation days (per product)
Product data → **Shipping** → *Extra preparation days* (each variation has its own box; empty takes the product's, 0 means none). The largest number in the cart is added to the lead time, as days (working days when "Count working days only" is on), for delivery and pickup. The booking window moves along with the first date, so a slow product never leaves the shopper without a date. The server refuses a date that is too early on both checkouts. On the order screen the shop may still set any date; the order note then warns. WooCommerce's product CSV export (with custom meta) and import carry `_paga_prep_days`.

### Why the first date is late
One line under the picker, only when the first date is later than usual: "Earliest date: Monday, 28 December. “Oak table” needs 5 extra days." or "Orders after 14:00 are prepared the next day." On the Checkout block it appears under the date field.

### Invoices and export plugins
Orders carry plain metas for export plugins: `_paga_delivery_date` (Y-m-d), `_paga_delivery_time` (as shown), `_paga_delivery_type` (`delivery` or `pickup`), `_paga_delivery_location`. They follow changes and removal on the order screen. Orders from before this version get them when they are next saved there. The "PDF Invoices & Packing Slips" plugin's documents show the date (action `wpo_wcpdf_after_order_data`).

### Paga → Delivery & pickup
* **Schedule → Calendar**: a month grid. Each day shows how many deliveries and pickups are booked, and whether delivery is closed or on holiday. Move between months, or export the month as CSV.
* **Schedule → day view** (choose a day, or "Today"): every order of the day with its time, method, customer and phone, address, items, status and total. Below it, a **pick list** adds up the products to prepare across the day's orders. You can print the page or export the day as CSV.
* **Schedule → Slot capacity**: 14 days for delivery and for each pickup location. Each date and slot shows *booked / capacity* (∞ when unlimited), with links to the orders. Full cells are highlighted. Holidays and closed days are marked. "Earlier" and "Later" move the window.

### Changing a booking on the order screen
Open the order. Under the shipping address there is a **Delivery / pickup date** field and a **Method and time** list (delivery or a pickup location, with its time slots). Change them and press **Update**.
* It works on orders that have no date yet, including orders you created by hand.
* Emptying the date removes the booking and frees the slot.
* The shop decides here, so capacity, lead time and holidays are not enforced. If the new slot is already full, the order note says so.
* The slot fee the customer paid is not changed.

### Customers change their own date
Switch on *Let customers change their date*. Below the delivery details of an order there is then a "Change the date" list: in My Account, on the order confirmation page, and through a link in the order emails for guests.
* The list has the dates and times that are free, in the same place and at the same fee, so nothing has to be paid or refunded. Lead time, holidays, capacity and extra preparation days count as at checkout.
* It is open until N hours before the chosen time (or before the day starts, without a time), while the order is pending, on hold or processing.
* The customer gets the new date as a customer note by email, you get an email with the new and the old date, and the order keeps both notes.
* The link of a guest is signed for that one order. The order of an account needs signing in.

### Reminders
Switch on *Send a reminder by email*. One email goes out N days before the date, between 10:00 and 20:00 in your shop's time zone.
* Only for orders being processed (or with a status of your own), not for unpaid, completed, cancelled or refunded ones, and not on the day of the order.
* When the date changes, the new date gets its own reminder.
* Tags: `{first_name}`, `{order_number}`, `{delivery_date}`, `{delivery_details}`, `{change_button}` (only while the date can still be changed), `{store_name}`.

### Express pay (Apple Pay, Google Pay…)
A wallet button pays from its own sheet and cannot show the date picker. Paga recognises the Apple Pay, Google Pay and similar buttons of the Stripe and WooPayments gateways (add others with the `pagapress_fields_express_gateways` filter). When the date or time is required and the buyer has not chosen one, the order is accepted anyway and flagged:
* an order note and a red line on the order screen,
* an alert on the Paga Overview page, linking to a list of the open orders without a date.

Set the date on the order screen and the flag clears. A date the buyer did choose before pressing the wallet button is kept, and full or closed slots are still refused. To refuse such orders instead, return `false` from the `pagapress_delivery_express_allow` filter.
* **Slots, locations & holidays**: a repeater editor.
  * **Time slots**: start, end, capacity (orders per slot per day, 0 = unlimited), fee, an optional label, and weekdays (empty = every delivery day).
  * **Pickup locations**: name, address, enabled flag, preparation time in hours, an optional cutoff, max pickups per day, optional opening hours per weekday (off = every weekday you deliver, at any time), and the location's own slots. Slots outside opening hours are not offered.
  * **Holidays**: a single date or a range, with an "Every year" option. Recurring ranges can wrap the year end, e.g. 24 Dec – 2 Jan.

### When the picker is not shown (classic checkout)
Some themes and page builders leave out the WooCommerce hook that draws the picker. When a date or time is required and the posted checkout never had the picker, the order is accepted and flagged the same way as above, with its own note. **Paga → Delivery & pickup** then shows a warning for 14 days after the last such order. A posted date is checked as usual, and paying for an existing order is not affected.

### What the shopper sees
* **Classic checkout**: a fieldset with a legend, date "chips" grouped by "This week / Next week / Week of …", then the slot radios for the chosen date. Each slot shows its remaining capacity and fee.
  * For pickup, the location radios come first.
  * Changing the date announces the number of available slots through `aria-live`.
  * Focus is kept when WooCommerce re-renders the checkout.
  * Totals are refreshed only when the slot fee changes.
* **Checkout block**: "Delivery (or pickup) date", "Time slot" and, when you have more than one location, "Pickup location" selects in *Additional order information*.
  * With JavaScript, unavailable dates and full slots are disabled in the lists, a hint shows "3 left · +$5.00", and the slot fee is updated live.
  * The location select only shows when pickup is chosen (WooCommerce 9.9+ conditional fields).
  * A block pickup location whose name matches one of your locations is mapped automatically.
* **Order**: the details appear on the thank-you page (classic and block themes), in My Account → View order, in customer and admin emails (HTML and plain text), on the admin order screen (with the booking state Reserved or Released) and in the orders list.

## For developers

### Storage
* Option `pagapress_delivery_config` (not autoloaded): `{slots:[…], locations:[…], holidays:[…]}`. It is sanitized by `Config::sanitize()`, and slot ids are unique across all locations.
* Order meta `_pagapress_delivery`: `{type: delivery|pickup, date: Y-m-d, slot_id, slot_label, slot_start, slot_end, location_id, location_label, location_address, fee, timezone}`.
  * Dates are store-local `Y-m-d` plus a slot id, never a timestamp in the visitor's timezone.
  * Slot fee items carry the meta `_pagapress_delivery_fee`.
* Order metas `_paga_delivery_date`, `_paga_delivery_time`, `_paga_delivery_type`, `_paga_delivery_location` (see above). Product and variation meta `_paga_prep_days`. Transient `pagapress_delivery_max_prep`: the largest number in the shop.
* Order meta `_pagapress_delivery_missing`: set when an order was accepted without a required date or time. Holds the wallet type, or `no_picker`. Removed when the shop sets the date.
* Option `pagapress_delivery_no_picker` (not autoloaded): time of the last order whose checkout did not show the picker.
* Order meta `_pagapress_delivery_reminded`: the date the customer was reminded of (`date|n` after n failed tries). Hourly Action Scheduler job `pagapress_delivery_reminders`, only while reminders are on.
* Table `{prefix}pagapress_delivery_bookings` (`order_id` UNIQUE, `type`, `location_id`, `date`, `slot_id`, `status` reserved|released, `created`, `updated`). Index `capacity(type, location_id, date, status, slot_id)`.

### Engine
`PagaPress\Modules\Delivery\Availability` is pure, with no WordPress calls.

Construct it with `new Availability( $rules, DateTimeZone $tz, ?callable $capacity_cb )`. Methods:
* `dates( DateTimeImmutable $now, array $booked, int $limit = 0 )`
* `slots( $date, $now, $booked, $include_unavailable = false )`
* `check( $date, $slot_id, $now, $booked, $slot_required )` returns `''` or one of: `invalid_date`, `date_unavailable`, `day_full`, `slot_required`, `invalid_slot`, `slot_unavailable`, `slot_full`.
* `earliest( $now )` (lead time, then the rule `extra_days`)
* `last_date( $now )`, `blocked_reason( $now, $booked )`, `delay_reason( … )`
* `is_holiday( $date, $holidays )`

`$booked` is `[ 'Y-m-d|slot_id' => n ]`. The rules format is documented in `Config::normalize_rules()`. Tests are in `tests/unit/DeliveryAvailabilityTest.php` and cover:
* the cutoff
* DST spring-forward and fall-back
* single, range and recurring holidays, including the year-end wrap
* full slots and day capacity
* business-day and calendar lead times across weekends
* slots that have already started or fall inside the buffer
* pickup hours
* config sanitizing and method mapping

### Capacity and race safety
* **Classic checkout**:
  1. `woocommerce_after_checkout_validation` validates against live counts.
  2. `woocommerce_checkout_create_order` takes a MySQL `GET_LOCK` per date and location, re-counts, and throws if the slot filled in the meantime. WooCommerce shows that message as a checkout error.
  3. `woocommerce_checkout_order_created` reserves the booking and releases the lock.
  * The picker hook also prints a hidden `pagapress_delivery_hook` field (outside the refreshed fragment). `woocommerce_checkout_process` treats a checkout with neither that field, the picker's own field nor a date as "picker not shown".
* **Checkout block**:
  1. `woocommerce_store_api_checkout_update_customer_from_request` syncs the posted choice to the session before totals are calculated, so the fee is correct. When no date field was registered, an old classic choice that is full or closed is dropped here, so its fee is not charged.
  2. `woocommerce_store_api_checkout_update_order_from_request` (POST only) takes the lock, re-checks, and throws a `RouteException`: 409 when the slot or day is full, 400 when the choice is missing or invalid. When no date field was registered nothing is refused for a missing choice: only a still-valid date from the classic picker, or a wallet order, goes further.
  3. `woocommerce_store_api_checkout_order_processed` reserves the booking.
* **Releasing**: `woocommerce_order_status_changed` releases capacity on cancelled, refunded, failed or trash. When an order moves from one of those statuses back to an active status, it is re-reserved. This always succeeds; if the slot is now over capacity, an order note says so. Trashing an order (HPOS `woocommerce_trash_order` or legacy `wp_trash_post`) releases capacity; untrashing re-reserves it; deleting the order deletes the row. Each change adds an order note.
* The context passed to the filters also carries `extra_days` and `extra_name`; the rules carry `extra_days`.
* **Endpoint**: `wc-ajax=pagapress_delivery_slots` (front nonce), with POST `date`, `slot`, `location`. It returns `{type, location, usesSlots, dates:[{date,label}], slots:[{id,label,fee,fee_text,remaining,checked}], valid, why}`.
* **Block JS**: `PagaPress.refreshCheckout({action:'delivery_select', date, slot, location})` is handled on `pagapress_store_api_update`.

### Hooks
| Hook | Type | Description |
|---|---|---|
| `pagapress_delivery_available_dates` | filter `( array $dates, array $ctx )` | Available dates (each with `slots`). `$ctx = ['type','rate','location_id']`. Validation respects it. |
| `pagapress_delivery_slots_for_date` | filter `( array $slots, string $date, array $ctx )` | Available slots of one date. Validation respects it. |
| `pagapress_delivery_capacity` | filter `( int $capacity, string $date, array $slot, array $ctx )` | Capacity of a slot on a date (0 = unlimited). |
| `pagapress_delivery_booked` | action `( int $order_id, array $meta, WC_Order $order )` | A booking was reserved at checkout. |
| `pagapress_delivery_changed` | action `( int $order_id, array $meta, array $old, WC_Order $order )` | The shop changed or removed (`$meta` empty) the booking on the order screen, or the customer changed it. |
| `pagapress_delivery_change_statuses` | filter `( string[] $statuses, WC_Order $order )` | Order statuses in which customers may change their date (default pending, on-hold, processing). |
| `pagapress_delivery_changed_recipient` | filter `( string $to, WC_Order $order )` | Who is told that a customer changed the date (default: the recipient of WooCommerce's "New order" email). |
| `pagapress_delivery_send_reminder` | filter `( bool $send, WC_Order $order, array $meta )` | Return `false` to leave out a reminder. |
| `pagapress_delivery_express_allow` | filter `( bool $allow, string $code, string $type )` | Whether an express-pay order may be placed without a required date, time or pickup location. Default `true`. |
| `pagapress_delivery_rules` | filter `( array $rules, array $ctx )` | Engine rules: lead time, cutoff, weekdays, holidays, slots, day capacity, hours. |
| `pagapress_delivery_slot_fee` | filter `( float $fee, ?array $slot, array $choice, array $ctx )` | Fee of the chosen slot. |
| `pagapress_delivery_pickup_methods` | filter `( string[] $ids )` | Shipping method ids treated as pickup (default `local_pickup`, `pickup_location`). |
| `pagapress_delivery_release_statuses` | filter `( string[] $statuses )` | Statuses that free capacity (default cancelled, refunded, failed, trash). |
| `pagapress_delivery_classic_hook` | filter `( string $hook )` | Action used to print the classic picker. |
| `pagapress_delivery_picker_vars` | filter `( array $vars, array $ctx )` | Template variables of `delivery/picker`. |
| `pagapress_delivery_block_field_args` | filter `( array $args )` | Args passed to `woocommerce_register_additional_checkout_field()`. |
| `pagapress_delivery_display_rows` | filter `( array $rows, array $meta )` | Label/value rows shown on order screens and in emails. |
| `pagapress_delivery_config_saved` | action `( array $config )` | The slots, locations and holidays editor was saved. |

Templates `delivery/picker`, `delivery/order-summary` and `delivery/change-date` can be overridden from `yourtheme/pagapress/delivery/`.

### Known limitations
* **Block checkout**:
  * The fields are registered as optional because whether they are required depends on the shipping method. The server enforces "required" and shows a clear error, but the block labels the selects "(optional)".
  * The date options are the union of every context's rule-based dates, reaching as far as the slowest product could push them (outside the cart's own range they are hidden by script). The slot list is the union of all slots, with location slots prefixed by the location name when there are several locations. Without JavaScript, unavailable options stay in the lists and are rejected on the server.
  * Disabling options in WooCommerce's React-controlled selects is a DOM enhancement, not something the block API supports.
* Orders created in the admin or through the REST API get no booking until you set the date on the order screen.
* There is no per-postcode or per-zone slot rule, no product-based capacity, no extra preparation days per category and no Subscriptions renewal carry-over (see the roadmap in `r6`).
