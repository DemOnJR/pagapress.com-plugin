<?php
/**
 * Focus shell header: logo, secure badge, back-to-cart link.
 *
 * Override: yourtheme/pagapress/checkout/shell-header.php
 *
 * @var array $shell See Module::shell_vars().
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<header class="pagapress-shell-header">
	<div class="pagapress-shell-header__inner">
		<a class="pagapress-shell-header__brand" href="<?php echo esc_url( $shell['home_url'] ); ?>">
			<?php if ( ! empty( $shell['logo'] ) ) : ?>
				<img src="<?php echo esc_url( $shell['logo'] ); ?>" alt="<?php echo esc_attr( $shell['site_name'] ); ?>" class="pagapress-shell-header__logo" />
			<?php else : ?>
				<span class="pagapress-shell-header__name"><?php echo esc_html( $shell['site_name'] ); ?></span>
			<?php endif; ?>
		</a>
		<?php if ( ! empty( $shell['secure_text'] ) ) : ?>
			<span class="pagapress-shell-header__secure">
				<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 1 1 6 0v3H9z"/></svg>
				<?php echo esc_html( $shell['secure_text'] ); ?>
			</span>
		<?php endif; ?>
		<?php if ( ! empty( $shell['back_url'] ) ) : ?>
			<a class="pagapress-shell-header__back" href="<?php echo esc_url( $shell['back_url'] ); ?>">
				<span aria-hidden="true">&larr;</span> <?php echo esc_html( $shell['back_label'] ); ?>
			</a>
		<?php endif; ?>
	</div>
</header>
