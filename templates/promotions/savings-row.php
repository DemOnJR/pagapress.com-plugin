<?php
/**
 * "You saved" row in the classic cart totals and checkout review table (after the order total).
 *
 * Override: yourtheme/pagapress/promotions/savings-row.php
 *
 * @var string $label  Row label.
 * @var string $amount Formatted amount (wc_price HTML).
 * @var array  $state  Savings breakdown (total, items, sale, coupons, shipping, codes, applied).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<tr class="pagapress-promo-saved">
	<th><?php echo esc_html( $label ); ?></th>
	<td data-title="<?php echo esc_attr( $label ); ?>"><strong><?php echo wp_kses_post( $amount ); ?></strong></td>
</tr>
