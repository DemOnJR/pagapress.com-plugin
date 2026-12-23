# Texts and languages (`texts`)

Change the words shoppers see most, and show your own texts in the shopper's language. This is not a module: it is always there.

## For store owners

### Your own words

**Paga → Checkout design → Texts** lists 19 texts in four groups: *Side cart*, *Checkout*, *Delivery & pickup* and *After-purchase offer*. A group shows only while its tool is on. Each box shows the standard text in grey. Type your own to replace it; empty the box to get the standard text back.

Some texts have a word in braces, such as `Spend {amount} more to unlock {reward}`. Paga fills it in. Move it where your sentence needs it, but keep it: a text without it is not saved.

What belongs to one offer, field, email or popup is not in this list. It is edited where you made it.

On the Checkout block, WooCommerce writes its own headings and buttons. This screen changes what Paga adds.

### Shops in more than one language

Paga's own texts are translated like those of any plugin. The texts **you** type are offered to WPML and Polylang, and shoppers read them in the language of the page:

| Plugin | Where to translate |
|---|---|
| WPML (String Translation) | **WPML → String Translation**, domain `pagapress` |
| Polylang | **Languages → Translations**, group `Paga` |

Open any Paga screen once after you changed a text, so the list knows it. A text without a translation shows as you typed it. There is one exception, the *Texts* screen: on a page in another language, Paga's own translation of the standard text is shown until yours is translated.

Included: titles, labels and buttons in the settings, your checkout fields with their hints and choices, delivery times and pickup places, offers, promotions, and the reminder emails and text messages, which use the language the shopper had when the cart was left.

Orders keep your own words. The order screen, exports and the emails to you do not change with the shopper's language.

## For developers

| Hook | Type | Purpose |
|---|---|---|
| `pagapress_translatable_texts` | filter | `array $texts` (name => text) offered to WPML and Polylang. Keep a name once it is used: translations hang on it. |

```php
// Offer a text of your own, and show it in the language of the page.
add_filter( 'pagapress_translatable_texts', function ( $texts ) {
	$texts['myplugin_note'] = get_option( 'myplugin_note', '' );
	return $texts;
} );
echo esc_html( \PagaPress\Multilingual::translate( 'myplugin_note', get_option( 'myplugin_note', '' ) ) );
```

- `PagaPress\Multilingual::translate( $name, $text, $locale = '' )`: `$locale` (such as `de_DE`) for a text that is not for the current page, an email for example.
- `PagaPress\Settings::text( $module, $key, $locale = '' )`: a setting shoppers read. A module lists such settings in `texts()`.
- The standard texts work through WordPress's `gettext_paga` filter (priority 20), so they also apply in template files copied to a theme. They do not apply on admin screens, except in WooCommerce emails sent from there.
- Names: `setting_{module}_{key}`, `text_{id}`, `field_{key}_label`, `field_{key}_placeholder`, `field_{key}_choice_{value}`, `bump_{id}_headline`, `bump_{id}_description`, `bump_{id}_checkbox_label`, `offer_{id}_headline`, `offer_{id}_copy`, `promotion_{id}_label`, `promotion_{id}_badge`, `thankyou_{id}_heading`, `thankyou_{id}_html`, `recovery_step_{n}_{field}`, `delivery_time_{id}`, `delivery_place_{id}`, `delivery_address_{id}`.
- Saved texts are in the option `pagapress_settings` under `texts` (id => text). `PagaPress\Texts::STANDARD` has the ids.
