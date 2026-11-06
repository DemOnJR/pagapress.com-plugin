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
			<summary><?php esc_html_e( 'Why this price? (PagaPress promotions, visible to shop managers only)', 'pagapress' ); ?></summary>
			<ul>
				<?php foreach ( $trace as $pagapress_t ) : ?>
					<li>
						<strong>#<?php echo (int) $pagapress_t['id']; ?> <?php echo esc_html( $pagapress_t['name'] ); ?></strong>
						(<?php echo esc_html( $pagapress_t['phase'] ); ?>):
						<?php echo esc_html( 'applied' === $pagapress_t['status'] ? __( 'applied', 'pagapress' ) : __( 'skipped', 'pagapress' ) ); ?>
						<code><?php echo esc_html( $pagapress_t['reason'] ); ?></code>
						<?php if ( $pagapress_t['amount'] > 0 ) : ?>
							&minus;<?php echo wp_kses_post( wc_price( $pagapress_t['amount'] ) ); ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
	</td>
</tr>
