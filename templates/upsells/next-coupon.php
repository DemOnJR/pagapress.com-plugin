<?php
/**
 * Next-order coupon on the thank-you page, with an accessible copy button.
 *
 * Override: yourtheme/pagapress/upsells/next-coupon.php
 *
 * @var string     $code    Coupon code.
 * @var string     $heading Heading.
 * @var string     $offer   E.g. "10% off your next order".
 * @var string[]   $terms   Plain-text terms (min spend, expiry…).
 * @var string     $shop    Shop URL.
 * @var \WC_Order  $order
 * @var \WC_Coupon $coupon
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_uid = 'pagapress-nc-' . substr( md5( $code ), 0, 8 );
?>
<section class="pagapress-ty pagapress-next-coupon" aria-labelledby="<?php echo esc_attr( $pagapress_uid ); ?>-title">
	<h2 class="pagapress-ty__title" id="<?php echo esc_attr( $pagapress_uid ); ?>-title"><?php echo esc_html( $heading ); ?></h2>
	<p class="pagapress-next-coupon__offer"><?php echo esc_html( $offer ); ?></p>
	<div class="pagapress-next-coupon__row">
		<span class="pagapress-next-coupon__label" id="<?php echo esc_attr( $pagapress_uid ); ?>-label"><?php esc_html_e( 'Your code', 'pagapress' ); ?></span>
		<code class="pagapress-next-coupon__code" id="<?php echo esc_attr( $pagapress_uid ); ?>-code"><?php echo esc_html( $code ); ?></code>
		<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-next-coupon__copy" data-pagapress-copy="<?php echo esc_attr( $code ); ?>" aria-describedby="<?php echo esc_attr( $pagapress_uid ); ?>-code" hidden>
			<?php esc_html_e( 'Copy code', 'pagapress' ); ?>
		</button>
		<span class="pagapress-next-coupon__status" role="status" aria-live="polite"></span>
	</div>
	<?php if ( $terms ) : ?>
		<p class="pagapress-next-coupon__terms"><?php echo esc_html( implode( ' ', $terms ) ); ?></p>
	<?php endif; ?>
</section>
