<?php
/**
 * "Why this price?" panel for shop managers (classic cart/checkout, setting "admin_trace").
 *
 * Override: yourtheme/pagapress/promotions/trace.php
 *
 * @var array $trace Entries: id, name, phase, status (applied|skipped), reason, amount.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $trace ) ) {
	return;
}
?>
<tr class="pagapress-promo-trace">
	<td colspan="2">
		<details>
			<summary><?php esc_html_e( 'Why this price? (Paga promotions, visible to shop managers only)', 'paga' ); ?></summary>
			<ul>
				<?php foreach ( $trace as $pagapress_t ) : ?>
					<li>
						<strong><?php echo esc_html( $pagapress_t['name'] ); ?></strong>:
						<?php echo esc_html( 'applied' === $pagapress_t['status'] ? __( 'applied', 'paga' ) : __( 'not applied', 'paga' ) ); ?>
						<?php if ( $pagapress_t['amount'] > 0 ) : ?>
							&minus;<?php echo wp_kses_post( wc_price( $pagapress_t['amount'] ) ); ?>
						<?php endif; ?>
						<?php echo esc_html( \PagaPress\Modules\Promotions\Reasons::text( (string) $pagapress_t['reason'], $trace ) ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
	</td>
</tr>
