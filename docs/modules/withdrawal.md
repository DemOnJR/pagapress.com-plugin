# Withdrawal button (`withdrawal`)

Since 19 June 2026, shops that sell to consumers in the European Union have to let them withdraw from a contract online, as easily as they ordered (Directive (EU) 2023/2673). This tool adds the button, the form, the confirmation and a list for you. Off by default.

It is a tool, not legal advice. Which of your products have a right of withdrawal, and what your terms have to say, is for you or your lawyer to decide.

## For store owners

Switch it on under **Paga → Modules**. Paga makes a page called "Withdraw from a contract" (shortcode `[pagapress_withdrawal]`) and links to it at the bottom of every page. If you delete the page, the status line has a link that makes it again.

**What a customer does**

1. They press **Withdraw from contract** on the order (My Account and the order confirmation page), in one of their order emails, or at the bottom of any page.
2. From an order, their name, email address and items are filled in, and they can untick items they keep or change how many of an item they give back. What is left can be withdrawn later. Without one, for example as a guest, they type the order number, or describe the order.
3. They press **Confirm withdrawal**. The page shows what was received and when, and the same goes out by email at once, with date, time and time zone.

A form is never refused because the order number is unknown: the customer gets the same answer, and you see "not found" in the list. This way nobody can use the form to find out who ordered what.

**What you do.** You get an email, and the request appears under **Paga → Withdrawals**. The order gets a private note. Paga changes neither the order nor the payment: take the goods back, refund in the order, then press **Mark as done**. If a confirmation could not be sent, the list says so and has a **Send it** button.

| Setting | Default | What it does |
|---|---|---|
| Link at the bottom of every page | On | Untick it only if you link the page in your own menu or footer. |
| Show the button on an order until | 30 days after it was completed | Customers have at least 14 days from the day the goods arrive. Your shop does not know that day, so leave some room. Orders that are not completed yet always have the button. After that, the form on the page still works. |
| Without a right of withdrawal | None | Products and categories that have no right of withdrawal, such as goods made to order. An order with only these has no button. |
| Words on the buttons | "Withdraw from contract", "Confirm withdrawal" | Change them only if your law asks for other words. |

**Who sees the button on an order.** Everyone, if your shop is in the EU. If it is elsewhere, customers with a billing or delivery address in the EU. Iceland, Liechtenstein and Norway count too. Orders that were never paid, were cancelled or are fully refunded have no button.

**Against misuse.** A visitor can send 20 forms an hour, and forms that do not come from an order can name the same email address five times a day. Sending the same form twice counts once. Behind a proxy that your shop does not know about, all visitors look like one, so the limit there is 200; to set the proxy, see Checkout protection.

**WooCommerce's own form.** WooCommerce has a plain withdrawal form since version 11.1, off by default. Use one of the two: what customers send there is not in Paga's list. Paga says so when both are on.

**Safe mode.** The button stays while safe mode is on, as you have to offer it. If the tool is off, the page asks customers to write to you instead.

**Personal data.** Requests are part of WordPress's "Export personal data". "Erase personal data" keeps them and says so, because they are your proof; to erase one, mark it as done and delete it in the list. They are deleted with the plugin when "Also erase everything when the plugin is deleted" is ticked under Diagnostics.

## For developers

Requests are in the table `{prefix}pagapress_withdrawals`. Templates: `templates/withdrawal/{button,form,done}.php`, which a theme can replace under `yourtheme/pagapress/withdrawal/`.

| Hook | Type | Purpose |
|---|---|---|
| `pagapress_withdrawal_applies` | filter | Whether an order has the button. |
| `pagapress_withdrawal_recipient` | filter | Who in the shop gets the email. |
| `pagapress_withdrawal_received` | action | After a request was stored. |
