<?php
/**
 * "Have a coupon?" disclosure inside the order summary. Applies the code through WooCommerce's
 * own wc-ajax=apply_coupon endpoint (exactly like Woo's checkout.js), then triggers update_checkout.
 * Not a nested <form>: it lives inside the checkout form.
 *
 * Override: yourtheme/pagapress/checkout/coupon.php
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-coupon">
	<button type="button" class="pagapress-coupon__toggle" aria-expanded="false" aria-controls="pagapress-coupon-panel">
		<?php esc_html_e( 'Have a coupon?', 'pagapress' ); ?>
	</button>
	<div class="pagapress-coupon__panel" id="pagapress-coupon-panel" hidden>
		<label for="pagapress-coupon-code" class="pagapress-coupon__label"><?php esc_html_e( 'Coupon code', 'pagapress' ); ?></label>
		<div class="pagapress-coupon__row">
			<input type="text" id="pagapress-coupon-code" class="pagapress-coupon__input" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="pagapress-coupon-msg" />
			<button type="button" class="pagapress-btn pagapress-coupon__apply"><?php esc_html_e( 'Apply', 'pagapress' ); ?></button>
		</div>
		<div class="pagapress-coupon__msg" id="pagapress-coupon-msg" role="status" aria-live="polite"></div>
	</div>
</div>
