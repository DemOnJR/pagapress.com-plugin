<?php
/**
 * Quantity-tier (volume) table on the product page, after the add-to-cart form.
 *
 * Override: yourtheme/pagapress/promotions/volume-table.php
 *
 * @var array  $rule  Compiled rule.
 * @var array  $rows  Rows: min (int), unit (price HTML, '' for variable products), save (text).
 * @var string $mode  bulk | tiered.
 * @var string $title Heading.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
$pagapress_id = 'pagapress-promo-tiers-' . (int) $rule['id'];
?>
<section class="pagapress-promo-tiers" aria-labelledby="<?php echo esc_attr( $pagapress_id ); ?>">
	<h3 class="pagapress-promo-tiers__title" id="<?php echo esc_attr( $pagapress_id ); ?>"><?php echo esc_html( $title ); ?></h3>
	<table class="pagapress-promo-tiers__table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Quantity', 'paga' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Price per item', 'paga' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $pagapress_r ) : ?>
				<tr>
					<th scope="row">
						<?php // "3+" keeps its order in right-to-left shops. ?>
						<bdi>
							<?php
							/* translators: %d: minimum quantity */
							echo esc_html( sprintf( __( '%d+', 'paga' ), $pagapress_r['min'] ) );
							?>
						</bdi>
					</th>
					<td>
						<?php echo $pagapress_r['unit'] ? wp_kses_post( $pagapress_r['unit'] ) : ''; ?>
						<?php if ( $pagapress_r['save'] ) : ?>
							<span class="pagapress-promo-tiers__save"><?php echo esc_html( $pagapress_r['save'] ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( 'tiered' === $mode ) : ?>
		<p class="pagapress-promo-tiers__note"><?php esc_html_e( 'Each price applies to the units within its band.', 'paga' ); ?></p>
	<?php endif; ?>
</section>
