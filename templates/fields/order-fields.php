<?php
/**
 * Custom checkout field values on the thank-you page and My Account > View order.
 *
 * Override: yourtheme/pagapress/fields/order-fields.php
 *
 * @var array     $values key => [label, value].
 * @var \WC_Order $order  Order.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="woocommerce-customer-details pagapress-order-fields">
	<h2 class="woocommerce-column__title"><?php esc_html_e( 'Additional information', 'paga' ); ?></h2>
	<table class="woocommerce-table shop_table pagapress-order-fields__table">
		<tbody>
			<?php foreach ( $values as $pagapress_row ) : ?>
				<tr>
					<th scope="row" style="text-align:start"><?php echo esc_html( $pagapress_row['label'] ); ?></th>
					<td><?php echo nl2br( esc_html( $pagapress_row['value'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</section>
