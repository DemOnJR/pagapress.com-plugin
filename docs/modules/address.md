# Address autocomplete (`address`)

Address suggestions on the billing/shipping street field of the classic **and** block checkout, with country-aware formatting that keeps house and flat numbers. Checkout block support: **full**.

## For store owners

**Paga → Fields & address → Address autocomplete**.

| Setting | Notes |
|---|---|
| Provider | **OpenStreetMap via Photon** (default, free, no API key) or **Google Places API (New)**. Without a Google key the module falls back to Photon. |
| Photon server URL | Default `https://photon.komoot.io` (public, fair use). For larger shops run your own Photon and enter its URL. Requests go through your own site (`wc-ajax=pagapress_address_search`), are cached, and customer IP addresses are not sent to the provider. |
| Google API key | Enable *Places API (New)* and restrict the key to your domain (HTTP referrer). It is used in the browser with session tokens (one billable session per selected address). |
| Use on | Billing and/or shipping address. |
| Characters before searching / Suggestions shown | Defaults 3 / 6. |
| Fill in the city from the postcode | When a postcode is entered and the city is empty (or was filled by us), the city — and the state when empty — is looked up. Never overwrites what the customer typed. |
| Lookups per minute per visitor | Rate limit (default 30). IPs are hashed, never stored. |
| Cache results (hours) | Default 24; postcode lookups are cached 7 days. |

Behaviour:
* Suggestions are limited to the country selected in the form, and only allowed selling/shipping countries are searched.
* Choosing a suggestion fills street + number, apartment/unit (address line 2), postcode, city and state. The country is never changed.
* House numbers and flats are kept: if the provider only knows the street, the number and "Flat 3"/"Apt 4B"/"#12" the customer typed are kept.
* An apartment that belongs to another address (for example the saved one) is cleared when the chosen address has none. One typed before or while entering this street is kept.
* Street order per country: house number first in US, GB, AU, CA, FR, IE, NZ…; street first in DE, NL, AT, CH, PL, IT, ES, BE, SE, NO, DK, FI… ("Calle Mayor, 5" style for ES/IT/PT/LatAm).
* States are mapped to WooCommerce codes (US/CA/AU and every country WooCommerce has a state list for, e.g. IT/ES provinces).
* "© OpenStreetMap contributors" is shown under Photon suggestions (required by the ODbL); "powered by Google" for Google.

Accessibility: ARIA 1.2 combobox — the input has `role="combobox"`, `aria-expanded`, `aria-controls`, `aria-activedescendant`; suggestions are a `listbox` of `option`s. ↓/↑ move, Enter selects, Esc closes, Tab leaves; the number of suggestions and the filled address are announced. Options are ≥ 44 px high and work in forced-colours mode.

## For developers

Endpoints (front, nonce `pagapress-front`, rate-limited):
* `wc-ajax=pagapress_address_search` — `q`, `country` → `{results:[{id, main, secondary, fields:{address_1,address_2,city,state,postcode,country}}]}` (Photon).
* `wc-ajax=pagapress_address_format` — `components` (JSON Google `addressComponents`), `q`, `country` → `{fields}`. No external request.
* `wc-ajax=pagapress_address_postcode` — `postcode`, `country` → `{city, state}`.

Formatting is done by `PagaPress\Modules\Address\AddressFormatter` (pure, unit-tested): `from_photon()`, `from_google()`, `format()`, `street_line()`, `state_code()`, `parse_query()`.

Block checkout: inputs `#billing-address_1` / `#shipping-address_1` etc. are filled with the native value setter + bubbling `input`/`change` events so React state updates; address line 2 is opened with the block's own toggle when needed. The suggestion popup is appended to `<body>` (React-owned DOM is not modified); a `MutationObserver` re-attaches after re-renders.

### Hooks

| Hook | Type | Description |
|---|---|---|
| `pagapress_address_provider` | filter `( string $provider )` | `photon` \| `google`. |
| `pagapress_address_photon_url` | filter `( string $url )` | Photon base URL. |
| `pagapress_address_photon_params` | filter `( array $params, string $q, string $country )` | Photon query args (array values become repeated params, e.g. `layer`, `countrycode`). |
| `pagapress_address_housenumber_first_countries` | filter `( string[] $countries )` | Countries writing "10 Downing Street". All others are street-first. |
| `pagapress_address_fields` | filter `( array $fields, array $place )` | Woo fields produced for a suggestion / Google place. |

JS: `document` receives `pagapress:address_filled` (`detail.section`, `detail.fields`, `detail.block`); `PagaPress.addressFill(section, isBlock, fields)` fills a form programmatically.

### Known limitations
* Public Photon only supports `default`, `de`, `en`, `fr` result languages.
* Photon's `city` can be a borough (e.g. "Westminster" for central London) because it follows OpenStreetMap boundaries.
