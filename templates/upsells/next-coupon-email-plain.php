<?php
/**
 * Next-order coupon block in the customer plain-text email.
 *
 * Override: yourtheme/pagapress/upsells/next-coupon-email-plain.php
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

echo "\n" . esc_html( wc_strtoupper( $heading ) ) . "\n\n";
echo esc_html( $offer ) . "\n";
/* translators: %s: coupon code */
echo esc_html( sprintf( __( 'Code: %s', 'pagapress' ), $code ) ) . "\n";
if ( $terms ) {
	echo esc_html( implode( ' ', $terms ) ) . "\n";
}
if ( $shop ) {
	echo esc_url_raw( $shop ) . "\n";
}
echo "\n----------------------------------------\n\n";
