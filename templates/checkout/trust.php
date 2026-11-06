<?php
/**
 * Trust badges + guarantee below the place-order button.
 *
 * Override: yourtheme/pagapress/checkout/trust.php
 *
 * @var array  $badges    id => label.
 * @var string $guarantee Sanitized HTML (wp_kses_post).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_icons = array(
	'secure'   => '<path d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 1 1 6 0v3H9z"/>',
	'returns'  => '<path d="M12 4V1L7 6l5 5V7a6 6 0 1 1-6 6H4a8 8 0 1 0 8-9z"/>',
	'shipping' => '<path d="M3 5h11v9h1.5l2-4H21v6h-1.2a2.5 2.5 0 0 1-4.6 0H9.8a2.5 2.5 0 0 1-4.6 0H3V5zm4.5 10.5a1 1 0 1 0 0 2 1 1 0 0 0 0-2zm10 0a1 1 0 1 0 0 2 1 1 0 0 0 0-2z"/>',
	'support'  => '<path d="M12 2a9 9 0 0 0-9 9v6a3 3 0 0 0 3 3h2v-8H5v-1a7 7 0 1 1 14 0v1h-3v8h2a3 3 0 0 0 3-3v-6a9 9 0 0 0-9-9z"/>',
	'privacy'  => '<path d="M12 1 3 5v6c0 5.5 3.8 10.7 9 12 5.2-1.3 9-6.5 9-12V5l-9-4zm-1.5 15.5-4-4 1.4-1.4 2.6 2.6 5.6-5.6 1.4 1.4-7 7z"/>',
);
?>
<div class="pagapress-trust">
	<?php if ( $badges ) : ?>
		<ul class="pagapress-trust__badges">
			<?php foreach ( $badges as $pagapress_id => $pagapress_label ) : ?>
				<li class="pagapress-trust__badge pagapress-trust__badge--<?php echo esc_attr( $pagapress_id ); ?>">
					<?php if ( isset( $pagapress_icons[ $pagapress_id ] ) ) : ?>
						<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><?php echo $pagapress_icons[ $pagapress_id ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG paths above. ?></svg>
					<?php endif; ?>
					<span><?php echo esc_html( $pagapress_label ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( '' !== trim( $guarantee ) ) : ?>
		<div class="pagapress-trust__guarantee"><?php echo wp_kses_post( $guarantee ); ?></div>
	<?php endif; ?>
</div>
