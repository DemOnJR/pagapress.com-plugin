# Delivery & pickup scheduling (`delivery`)

Delivery dates and time slots with capacity, lead times, a same-day cutoff, holidays and slot fees, plus local pickup scheduling (location + date + time). Replaces Iconic Delivery Slots, which has been retired, and Tyche's Order Delivery Date. It fixes the bugs users report about those plugins:
* Slots are released on cancel, refund, fail or trash.
* Everything uses the store timezone, and DST and month ends are handled.
* Cutoffs are enforced on the server.
* "00:00" is never shown when no slot is used.
* The slot appears in emails.
* Every label is translatable.

Checkout block support: **partial**. The block shows select fields that the server validates. On the classic checkout you get the full picker.

The module is off by default. Turn it on under **Paga → Modules**.

## For store owners

### Rules (Paga → Delivery & pickup → Settings)
| Setting | Meaning |
|---|---|
| Ask for a delivery date / Date is required | Turns delivery dates on. "Required" also covers the pickup date. |
| Offer time slots / Time slot is required | Slots come from the editor. If no slots are defined, the shopper only picks a date. |
| Lead time + unit (hours / days) | Minimum time between ordering and delivery. Hours count elapsed hours, so they are correct across DST changes. Days are calendar days. |
| Count lead days as delivery days only | "N business days". Disabled weekdays and holidays are skipped. An order placed on a non-delivery day counts from the next delivery day. |
| Same-day cutoff | HH:MM. Orders placed after this time are treated as placed at 00:00 the next day, and the lead time then applies. |
| Days ahead | Size of the booking window (0 = today only). |
| Delivery days | Weekdays on which you deliver. |
| Max deliveries per day | 0 = unlimited. Applies on top of the slot capacities. |
| Close slots N minutes before they start | A slot that has already started is always hidden. |
| Shipping methods that need a delivery date | All non-pickup methods, or only the selected method types or zone instances. |
| Schedule local pickup | `local_pickup` (classic) and the block's `pickup_location` use the pickup locations below. |
| Date picker | **Chips** (upcoming dates grouped by week) or the browser's native date field (min/max, slots are loaded per date). |
| Position | After shipping methods / before payment (default), or after the address fields. In the multi-step layout "after the address fields" puts the picker inside the Shipping step: "Continue" asks for a required date and time, and the last step shows what was chosen. |
| Show remaining capacity / only at or below N | Shows "3 left" next to a slot. |
| Slot fee label / taxable | Name and tax status of the fee line. |
| Add date / time fields to the Checkout block | Uses WooCommerce's additional checkout fields (8.9+). Without the fields (switched off, or an older WooCommerce) the block checkout asks for no date and refuses no order for lacking one. When a date is required and none is free in the whole booking window, both checkouts refuse the order and say so. |
| Orders list column | Adds a "Delivery / pickup" column. Works with HPOS and legacy order storage. |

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
* Order meta `_pagapress_delivery_missing`: set when an order was accepted without a required date or time. Holds the wallet type, or `no_picker`. Removed when the shop sets the date.
* Option `pagapress_delivery_no_picker` (not autoloaded): time of the last order whose checkout did not show the picker.
* Table `{prefix}pagapress_delivery_bookings` (`order_id` UNIQUE, `type`, `location_id`, `date`, `slot_id`, `status` reserved|released, `created`, `updated`). Index `capacity(type, location_id, date, status, slot_id)`.

### Engine
`PagaPress\Modules\Delivery\Availability` is pure, with no WordPress calls.

Construct it with `new Availability( $rules, DateTimeZone $tz, ?callable $capacity_cb )`. Methods:
* `dates( DateTimeImmutable $now, array $booked, int $limit = 0 )`
* `slots( $date, $now, $booked, $include_unavailable = false )`
* `check( $date, $slot_id, $now, $booked, $slot_required )` returns `''` or one of: `invalid_date`, `date_unavailable`, `day_full`, `slot_required`, `invalid_slot`, `slot_unavailable`, `slot_full`.
* `earliest( $now )`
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
* **Endpoint**: `wc-ajax=pagapress_delivery_slots` (front nonce), with POST `date`, `slot`, `location`. It returns `{type, location, usesSlots, dates:[{date,label}], slots:[{id,label,fee,fee_text,remaining,checked}], valid}`.
* **Block JS**: `PagaPress.refreshCheckout({action:'delivery_select', date, slot, location})` is handled on `pagapress_store_api_update`.

### Hooks
| Hook | Type | Description |
|---|---|---|
| `pagapress_delivery_available_dates` | filter `( array $dates, array $ctx )` | Available dates (each with `slots`). `$ctx = ['type','rate','location_id']`. Validation respects it. |
| `pagapress_delivery_slots_for_date` | filter `( array $slots, string $date, array $ctx )` | Available slots of one date. Validation respects it. |
| `pagapress_delivery_capacity` | filter `( int $capacity, string $date, array $slot, array $ctx )` | Capacity of a slot on a date (0 = unlimited). |
| `pagapress_delivery_booked` | action `( int $order_id, array $meta, WC_Order $order )` | A booking was reserved at checkout. |
| `pagapress_delivery_changed` | action `( int $order_id, array $meta, array $old, WC_Order $order )` | The shop changed or removed (`$meta` empty) the booking on the order screen. |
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

Templates `delivery/picker` and `delivery/order-summary` can be overridden from `yourtheme/pagapress/delivery/`.

### Known limitations
* **Block checkout**:
  * The fields are registered as optional because whether they are required depends on the shipping method. The server enforces "required" and shows a clear error, but the block labels the selects "(optional)".
  * The date options are the union of every context's rule-based dates. The slot list is the union of all slots, with location slots prefixed by the location name when there are several locations. Without JavaScript, unavailable options stay in the lists and are rejected on the server.
  * Disabling options in WooCommerce's React-controlled selects is a DOM enhancement, not something the block API supports.
* Orders created in the admin or through the REST API get no booking until you set the date on the order screen.
* There is no per-postcode or per-zone slot rule, no product-based capacity and no Subscriptions renewal carry-over (see the roadmap in `r6`).
