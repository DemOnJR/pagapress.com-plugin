<?php
/**
 * "You saved" row inside the side cart totals (`<dl class="pagapress-sc__totals">`).
 *
 * Override: yourtheme/pagapress/promotions/savings-sidecart.php
 *
 * @var string $label  Row label.
 * @var string $amount Formatted amount (wc_price HTML).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-sc__total pagapress-sc__total--saved pagapress-promo-saved">
	<dt><?php echo esc_html( $label ); ?></dt>
	<dd><?php echo wp_kses_post( $amount ); ?></dd>
</div>
