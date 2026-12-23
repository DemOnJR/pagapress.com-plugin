<?php
/**
 * Promotion badge and optional countdown on product pages and in the catalog loop.
 *
 * Override: yourtheme/pagapress/promotions/badge.php
 *
 * @var string $text    Badge text ('' = countdown only).
 * @var int    $end     End timestamp (UTC) for the countdown, 0 = none.
 * @var string $end_txt End date formatted for the store (static fallback / screen readers).
 * @var string $context single | loop.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-promo-badge pagapress-promo-badge--<?php echo esc_attr( $context ); ?>">
	<?php if ( '' !== $text ) : ?>
		<span class="pagapress-promo-badge__text"><bdi><?php echo esc_html( $text ); ?></bdi></span>
	<?php endif; ?>
	<?php if ( $end ) : ?>
		<span class="pagapress-promo-countdown" data-end="<?php echo esc_attr( (string) $end ); ?>">
			<?php
			/* translators: %s: end date */
			echo esc_html( sprintf( __( 'Ends %s', 'paga' ), $end_txt ) );
			?>
		</span>
	<?php endif; ?>
</div>
