<?php
/**
 * Side cart shell (printed in wp_footer). Contents are lazy-filled from the `div.pagapress-sc__contents` fragment.
 *
 * Override: yourtheme/pagapress/sidecart/drawer.php
 *
 * @var string $title    Drawer title.
 * @var int    $count    Items in cart (server-side; refreshed by the `span.pagapress-sc-count` fragment).
 * @var bool   $button   Show the floating button.
 * @var string $position left|right.
 * @var bool   $mobile   Enabled on mobile.
 * @var string $mode     Checkout mode: page|drawer (drawer adds the checkout view; the iframe is created by JS).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-sc pagapress-sc--<?php echo esc_attr( $position ); ?><?php echo $mobile ? '' : ' pagapress-sc--no-mobile'; ?><?php echo 'drawer' === ( $mode ?? 'page' ) ? ' pagapress-sc--drawer-checkout' : ''; ?>" id="pagapress-sc" hidden>
	<div class="pagapress-sc__overlay" data-pagapress-sc-close></div>
	<div class="pagapress-sc__panel" id="pagapress-sc-panel" role="dialog" aria-modal="true" aria-labelledby="pagapress-sc-title" tabindex="-1">
		<div class="pagapress-sc__header">
			<h2 class="pagapress-sc__title" id="pagapress-sc-title" tabindex="-1"><?php echo esc_html( $title ); ?></h2>
			<button type="button" class="pagapress-sc__close" data-pagapress-sc-close aria-label="<?php echo esc_attr__( 'Close cart', 'pagapress' ); ?>">
				<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 20 20"><path d="M4 4l12 12M16 4L4 16" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
			</button>
		</div>
		<div class="pagapress-sc__status pagapress-sr-only" role="status" aria-live="polite"></div>
		<div class="pagapress-sc__contents" data-pending="1" aria-busy="true">
			<p class="pagapress-sc__loading"><span class="pagapress-spinner" aria-hidden="true"></span> <?php esc_html_e( 'Loading your cart…', 'pagapress' ); ?></p>
		</div>
		<?php if ( 'drawer' === ( $mode ?? 'page' ) ) : ?>
			<div class="pagapress-sc__checkout-view" hidden>
				<div class="pagapress-sc__checkout-bar">
					<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-sc__back" data-pagapress-sc-back>
						<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="M10 3L5 8l5 5" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>
						<?php esc_html_e( 'Back to cart', 'pagapress' ); ?>
					</button>
				</div>
				<div class="pagapress-sc__frame-wrap" aria-busy="true">
					<p class="pagapress-sc__loading pagapress-sc__frame-loading"><span class="pagapress-spinner" aria-hidden="true"></span> <?php esc_html_e( 'Loading checkout…', 'pagapress' ); ?></p>
				</div>
				<?php /* Focus wrap: Tab out of the iframe returns to the top of the dialog. */ ?>
				<span class="pagapress-sc__wrap" tabindex="0" data-pagapress-sc-wrap></span>
			</div>
		<?php endif; ?>
	</div>
</div>
<?php if ( $button ) : ?>
	<button type="button" class="pagapress-sc-toggle pagapress-sc-toggle--<?php echo esc_attr( $position ); ?><?php echo $mobile ? '' : ' pagapress-sc--no-mobile'; ?> pagapress-open-cart" aria-haspopup="dialog" aria-controls="pagapress-sc-panel" aria-expanded="false">
		<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24"><path d="M3 4h2l2.4 10.2a2 2 0 0 0 2 1.6h7.2a2 2 0 0 0 2-1.5L20 8H6.2" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/><circle cx="10" cy="20" r="1.5" fill="currentColor"/><circle cx="17" cy="20" r="1.5" fill="currentColor"/></svg>
		<span class="pagapress-sr-only"><?php esc_html_e( 'Open cart', 'pagapress' ); ?>,</span>
		<span class="pagapress-sc-count" data-count="<?php echo esc_attr( (string) $count ); ?>"<?php echo $count ? '' : ' hidden'; ?>><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
		<span class="pagapress-sr-only"><?php esc_html_e( 'items', 'pagapress' ); ?></span>
	</button>
<?php endif; ?>
