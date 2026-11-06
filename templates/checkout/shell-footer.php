<?php
/**
 * Focus shell footer.
 *
 * Override: yourtheme/pagapress/checkout/shell-footer.php
 *
 * @var array $shell See Module::shell_vars().
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<footer class="pagapress-shell-footer">
	<div class="pagapress-shell-footer__inner">
		<?php if ( ! empty( $shell['footer_html'] ) ) : ?>
			<div class="pagapress-shell-footer__text"><?php echo wp_kses_post( $shell['footer_html'] ); ?></div>
		<?php endif; ?>
		<?php if ( ! empty( $shell['links'] ) ) : ?>
			<nav aria-label="<?php esc_attr_e( 'Store policies', 'pagapress' ); ?>">
				<ul class="pagapress-shell-footer__links">
					<?php foreach ( $shell['links'] as $pagapress_url => $pagapress_label ) : ?>
						<li><a href="<?php echo esc_url( $pagapress_url ); ?>"><?php echo esc_html( $pagapress_label ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			</nav>
		<?php endif; ?>
		<p class="pagapress-shell-footer__copy">&copy; <?php echo esc_html( gmdate( 'Y' ) . ' ' . $shell['site_name'] ); ?></p>
	</div>
</footer>
