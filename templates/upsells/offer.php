<?php
/**
 * Post-purchase offer on the thank-you page. Works without JavaScript (forms POST to wc-ajax and redirect).
 *
 * Override: yourtheme/pagapress/upsells/offer.php
 *
 * @var array       $offer         Offer (Offers::get()).
 * @var \WC_Product $product
 * @var array|null  $choice        Size or colour to choose (see offer-choice.php), null when there is nothing to choose.
 * @var string      $price_html    Discounted price (display incl./excl. tax as the shop is set up).
 * @var string      $regular_html  Original price, '' when there is no discount.
 * @var string      $shipping_note
 * @var int         $seconds       Seconds left before the offer expires.
 * @var string      $accept_url
 * @var string      $dismiss_url
 * @var array       $fields        Hidden fields (nonce, order_id, key, offer_id).
 * @var \WC_Order   $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_minutes = (int) floor( $seconds / 60 );
$pagapress_secs    = $seconds % 60;
$pagapress_image   = $product->get_image( 'woocommerce_thumbnail', array( 'alt' => '' ) );
?>
<section class="pagapress-upsell" id="pagapress-upsell" aria-labelledby="pagapress-upsell-title" data-pagapress-upsell>
	<p class="pagapress-upsell__timer">
		<?php esc_html_e( 'This one-time offer expires in', 'paga' ); ?>
		<span class="pagapress-upsell__countdown" role="timer" aria-live="off" data-pagapress-countdown="<?php echo esc_attr( (string) $seconds ); ?>"><?php echo esc_html( sprintf( '%02d:%02d', $pagapress_minutes, $pagapress_secs ) ); ?></span>
	</p>
	<div class="pagapress-upsell__body">
		<?php if ( $pagapress_image ) : ?>
			<div class="pagapress-upsell__media"><?php echo wp_kses_post( $pagapress_image ); ?></div>
		<?php endif; ?>
		<div class="pagapress-upsell__content">
			<h2 class="pagapress-upsell__headline" id="pagapress-upsell-title"><?php echo esc_html( $offer['headline'] ? $offer['headline'] : __( 'Add this to your order', 'paga' ) ); ?></h2>
			<p class="pagapress-upsell__product"><?php echo esc_html( $product->get_name() ); ?></p>
			<p class="pagapress-upsell__price">
				<?php if ( $regular_html ) : ?>
					<del><span class="pagapress-sr-only"><?php esc_html_e( 'Original price:', 'paga' ); ?></span> <?php echo wp_kses_post( $regular_html ); ?></del>
				<?php endif; ?>
				<ins><span class="pagapress-sr-only"><?php esc_html_e( 'Offer price:', 'paga' ); ?></span> <?php echo wp_kses_post( $price_html ); ?></ins>
			</p>
			<?php if ( $offer['copy'] ) : ?>
				<div class="pagapress-upsell__copy"><?php echo wp_kses_post( wpautop( $offer['copy'] ) ); ?></div>
			<?php endif; ?>
			<?php if ( $shipping_note ) : ?>
				<p class="pagapress-upsell__shipping"><?php echo esc_html( $shipping_note ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<div class="pagapress-upsell__actions">
		<form method="post" action="<?php echo esc_url( $accept_url ); ?>" data-pagapress-endpoint="upsell_accept" class="pagapress-upsell__accept">
			<?php foreach ( $fields as $pagapress_name => $pagapress_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $pagapress_name ); ?>" value="<?php echo esc_attr( (string) $pagapress_value ); ?>" />
			<?php endforeach; ?>
			<?php
			if ( ! empty( $choice ) ) {
				\PagaPress\Templates::render( 'offer-choice', array( 'choice' => $choice, 'required' => true ) );
			}
			?>
			<button type="submit" class="pagapress-btn"><?php esc_html_e( 'Yes, add it to my order', 'paga' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( $dismiss_url ); ?>" data-pagapress-endpoint="upsell_dismiss" class="pagapress-upsell__dismiss">
			<?php foreach ( $fields as $pagapress_name => $pagapress_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $pagapress_name ); ?>" value="<?php echo esc_attr( (string) $pagapress_value ); ?>" />
			<?php endforeach; ?>
			<button type="submit" class="pagapress-btn pagapress-btn--ghost"><?php esc_html_e( 'No thanks', 'paga' ); ?></button>
		</form>
	</div>
	<p class="pagapress-upsell__note"><?php esc_html_e( 'This is a separate order. You will be taken to a secure payment page where you confirm it; saved payment methods can be used.', 'paga' ); ?></p>
</section>
