<?php
/**
 * Next-order coupon block in the customer HTML email (after the order table).
 *
 * Override: yourtheme/pagapress/upsells/next-coupon-email.php
 *
 * @var string    $code    Coupon code.
 * @var string    $heading Heading.
 * @var string    $offer   Offer line.
 * @var string[]  $terms   Terms.
 * @var string    $shop    Shop URL.
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-next-coupon-email" style="margin:0 0 32px;padding:16px 20px;border:2px dashed #c3c4c7;text-align:center;">
	<h2 style="margin:0 0 8px;"><?php echo esc_html( $heading ); ?></h2>
	<p style="margin:0 0 12px;"><?php echo esc_html( $offer ); ?></p>
	<p style="margin:0 0 12px;font-size:22px;font-weight:bold;letter-spacing:2px;font-family:Menlo,Consolas,monospace;"><?php echo esc_html( $code ); ?></p>
	<?php if ( $terms ) : ?>
		<p style="margin:0 0 12px;font-size:13px;"><?php echo esc_html( implode( ' ', $terms ) ); ?></p>
	<?php endif; ?>
	<?php if ( $shop ) : ?>
		<p style="margin:0;"><a href="<?php echo esc_url( $shop ); ?>"><?php esc_html_e( 'Shop again', 'pagapress' ); ?></a></p>
	<?php endif; ?>
</div>
