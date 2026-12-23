<?php
/**
 * The accepted after-purchase offer that is not paid yet, in the offer's place on the thank-you page.
 *
 * Override: yourtheme/pagapress/upsells/offer-unpaid.php
 *
 * @var string[]  $names      Names of the items in the second order.
 * @var string    $total_html What is left to pay.
 * @var string    $pay_url    Payment page of the second order.
 * @var \WC_Order $order      The order of this thank-you page.
 * @var \WC_Order $child      The second order.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-upsell pagapress-upsell--unpaid" id="pagapress-upsell" aria-labelledby="pagapress-upsell-title">
	<h2 class="pagapress-upsell__headline" id="pagapress-upsell-title"><?php esc_html_e( 'Your extra item is waiting for payment', 'paga' ); ?></h2>
	<p class="pagapress-upsell__product"><?php echo esc_html( implode( ', ', $names ) ); ?></p>
	<p class="pagapress-upsell__price"><?php echo wp_kses_post( $total_html ); ?></p>
	<div class="pagapress-upsell__actions">
		<a class="pagapress-btn" href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Pay for it now', 'paga' ); ?></a>
	</div>
</section>
