<?php
/**
 * Side cart contents. Delivered as the Woo cart fragment `div.pagapress-sc__contents`: keep that root element and class.
 *
 * Override: yourtheme/pagapress/sidecart/contents.php
 *
 * @var array         $items           Prepared items: key, item, product, name, permalink, thumbnail, meta, price, subtotal, qty, max, locked, removable.
 * @var \WC_Cart      $cart            Cart.
 * @var string        $rewards         Rewards bar HTML (escaped by its template).
 * @var int[]         $unlocked        Unlocked reward tier indexes.
 * @var string        $bumps           Bump slot HTML from the bumps module (escaped by its template).
 * @var \WC_Product[] $recommendations Products.
 * @var string        $recs_title      Heading.
 * @var bool          $coupon_form     Show coupon form.
 * @var string        $shop_url        Continue shopping URL.
 * @var string        $cart_url        Cart URL.
 * @var string        $checkout_url    Checkout URL.
 * @var string        $checkout_mode   page|drawer (drawer: the Checkout button opens the checkout inside the drawer).
 * @var bool          $skip_cart       "Skip cart page" is on (the View cart button is hidden).
 * @var int           $count           Item count.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-sc__contents" data-count="<?php echo esc_attr( (string) $count ); ?>" data-cart-hash="<?php echo esc_attr( $cart ? $cart->get_cart_hash() : '' ); ?>">
	<?php if ( empty( $items ) ) : ?>
		<div class="pagapress-sc__empty">
			<p><?php esc_html_e( 'Your cart is empty.', 'paga' ); ?></p>
			<a class="pagapress-btn" href="<?php echo esc_url( $shop_url ); ?>" data-focus-key="continue"><?php esc_html_e( 'Continue shopping', 'paga' ); ?></a>
		</div>
	<?php else : ?>
		<div class="pagapress-sc__scroll">
			<?php echo $rewards; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template output. ?>

			<ul class="pagapress-sc__items" aria-label="<?php echo esc_attr__( 'Cart items', 'paga' ); ?>">
				<?php
				foreach ( $items as $pagapress_i ) :
					$pagapress_name = wp_strip_all_tags( $pagapress_i['name'] );
					$pagapress_qid  = 'pagapress-sc-qty-' . $pagapress_i['key'];
					?>
					<li class="pagapress-sc__item" data-key="<?php echo esc_attr( $pagapress_i['key'] ); ?>">
						<div class="pagapress-sc__thumb">
							<?php
							if ( $pagapress_i['permalink'] ) {
								echo '<a href="' . esc_url( $pagapress_i['permalink'] ) . '" tabindex="-1" aria-hidden="true">' . wp_kses_post( $pagapress_i['thumbnail'] ) . '</a>';
							} else {
								echo wp_kses_post( $pagapress_i['thumbnail'] );
							}
							?>
						</div>
						<div class="pagapress-sc__info">
							<p class="pagapress-sc__name">
								<?php if ( $pagapress_i['permalink'] ) : ?>
									<a href="<?php echo esc_url( $pagapress_i['permalink'] ); ?>"><?php echo wp_kses_post( $pagapress_i['name'] ); ?></a>
								<?php else : ?>
									<?php echo wp_kses_post( $pagapress_i['name'] ); ?>
								<?php endif; ?>
							</p>
							<?php if ( $pagapress_i['meta'] ) : ?>
								<div class="pagapress-sc__meta"><?php echo wp_kses_post( $pagapress_i['meta'] ); ?></div>
							<?php endif; ?>
							<p class="pagapress-sc__price"><?php echo wp_kses_post( $pagapress_i['price'] ); ?></p>

							<div class="pagapress-sc__row">
								<?php if ( $pagapress_i['locked'] ) : ?>
									<span class="pagapress-sc__qty-fixed">
										<?php
										/* translators: %d: quantity */
										echo esc_html( sprintf( __( 'Qty: %d', 'paga' ), $pagapress_i['qty'] ) );
										?>
									</span>
								<?php else : ?>
									<div class="pagapress-sc__qty" data-key="<?php echo esc_attr( $pagapress_i['key'] ); ?>">
										<?php /* translators: %s: product name */ ?>
										<button type="button" class="pagapress-sc__step" data-step="-1" data-focus-key="dec-<?php echo esc_attr( $pagapress_i['key'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Decrease quantity of %s', 'paga' ), $pagapress_name ) ); ?>"><span aria-hidden="true">&minus;</span></button>
										<?php /* translators: %s: product name */ ?>
										<label class="pagapress-sr-only" for="<?php echo esc_attr( $pagapress_qid ); ?>"><?php echo esc_html( sprintf( __( 'Quantity of %s', 'paga' ), $pagapress_name ) ); ?></label>
										<input type="number" class="pagapress-sc__qty-input" id="<?php echo esc_attr( $pagapress_qid ); ?>" data-focus-key="qty-<?php echo esc_attr( $pagapress_i['key'] ); ?>" value="<?php echo esc_attr( (string) $pagapress_i['qty'] ); ?>" min="0"<?php echo $pagapress_i['max'] ? ' max="' . esc_attr( (string) $pagapress_i['max'] ) . '"' : ''; ?> step="1" inputmode="numeric" />
										<?php /* translators: %s: product name */ ?>
										<button type="button" class="pagapress-sc__step" data-step="1" data-focus-key="inc-<?php echo esc_attr( $pagapress_i['key'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Increase quantity of %s', 'paga' ), $pagapress_name ) ); ?>"<?php disabled( $pagapress_i['max'] && $pagapress_i['qty'] >= $pagapress_i['max'] ); ?>><span aria-hidden="true">+</span></button>
									</div>
								<?php endif; ?>
								<span class="pagapress-sc__subtotal"><?php echo wp_kses_post( $pagapress_i['subtotal'] ); ?></span>
							</div>
						</div>
						<?php if ( $pagapress_i['removable'] ) : ?>
							<?php /* translators: %s: product name */ ?>
							<button type="button" class="pagapress-sc__remove" data-key="<?php echo esc_attr( $pagapress_i['key'] ); ?>" data-focus-key="rm-<?php echo esc_attr( $pagapress_i['key'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s from cart', 'paga' ), $pagapress_name ) ); ?>">
								<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
							</button>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php echo $bumps; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bumps template output. ?>

			<?php if ( $recommendations ) : ?>
				<section class="pagapress-sc__recs" aria-labelledby="pagapress-sc-recs-title">
					<h3 class="pagapress-sc__recs-title" id="pagapress-sc-recs-title"><?php echo esc_html( $recs_title ); ?></h3>
					<ul class="pagapress-sc__recs-list">
						<?php foreach ( $recommendations as $pagapress_p ) : ?>
							<li class="pagapress-sc__rec">
								<a class="pagapress-sc__rec-thumb" href="<?php echo esc_url( $pagapress_p->get_permalink() ); ?>" tabindex="-1" aria-hidden="true"><?php echo wp_kses_post( $pagapress_p->get_image( 'woocommerce_gallery_thumbnail', array( 'alt' => '' ) ) ); ?></a>
								<div class="pagapress-sc__rec-info">
									<a class="pagapress-sc__rec-name" href="<?php echo esc_url( $pagapress_p->get_permalink() ); ?>"><?php echo esc_html( $pagapress_p->get_name() ); ?></a>
									<span class="pagapress-sc__rec-price"><?php echo wp_kses_post( $pagapress_p->get_price_html() ); ?></span>
								</div>
								<?php if ( $pagapress_p->is_type( 'simple' ) && $pagapress_p->supports( 'ajax_add_to_cart' ) && $pagapress_p->is_purchasable() && $pagapress_p->is_in_stock() ) : ?>
									<?php /* translators: %s: product name */ ?>
									<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-sc__rec-add" data-product_id="<?php echo esc_attr( (string) $pagapress_p->get_id() ); ?>" data-focus-key="rec-<?php echo esc_attr( (string) $pagapress_p->get_id() ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Add %s to cart', 'paga' ), $pagapress_p->get_name() ) ); ?>"><?php esc_html_e( 'Add', 'paga' ); ?></button>
								<?php else : ?>
									<?php /* translators: %s: product name */ ?>
									<a class="pagapress-btn pagapress-btn--ghost" href="<?php echo esc_url( $pagapress_p->get_permalink() ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Choose options for %s', 'paga' ), $pagapress_p->get_name() ) ); ?>"><?php esc_html_e( 'View', 'paga' ); ?></a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>
		</div>

		<div class="pagapress-sc__footer">
			<?php if ( $coupon_form ) : ?>
				<form class="pagapress-sc__coupon" novalidate>
					<label for="pagapress-sc-coupon" class="pagapress-sc__coupon-label"><?php esc_html_e( 'Coupon code', 'paga' ); ?></label>
					<div class="pagapress-sc__coupon-row">
						<input type="text" id="pagapress-sc-coupon" name="coupon" data-focus-key="coupon" autocomplete="off" />
						<button type="submit" class="pagapress-btn pagapress-btn--ghost" data-focus-key="coupon-apply"><?php esc_html_e( 'Apply', 'paga' ); ?></button>
					</div>
				</form>
			<?php endif; ?>

			<dl class="pagapress-sc__totals">
				<div class="pagapress-sc__total pagapress-sc__total--subtotal">
					<dt><?php esc_html_e( 'Subtotal', 'paga' ); ?></dt>
					<dd><?php echo wp_kses_post( $cart->get_cart_subtotal() ); ?></dd>
				</div>
				<?php foreach ( $cart->get_coupons() as $pagapress_code => $pagapress_coupon ) : ?>
					<div class="pagapress-sc__total pagapress-sc__total--coupon">
						<dt>
							<?php
							// Automatic discounts: their name, and nothing to remove.
							$pagapress_auto = \PagaPress\Modules\Promotions\Api::is_pagapress_code( (string) $pagapress_code );
							/* translators: %s: coupon code */
							$pagapress_label = sprintf( __( 'Coupon: %s', 'paga' ), wc_format_coupon_code( $pagapress_code ) );
							echo $pagapress_auto ? wp_kses_post( wc_cart_totals_coupon_label( $pagapress_coupon, false ) ) : esc_html( $pagapress_label );
							?>
							<?php if ( ! $pagapress_auto ) : ?>
							<?php /* translators: %s: coupon code */ ?>
							<button type="button" class="pagapress-sc__coupon-remove" data-coupon="<?php echo esc_attr( $pagapress_code ); ?>" data-focus-key="coupon-rm-<?php echo esc_attr( $pagapress_code ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Remove coupon %s', 'paga' ), $pagapress_code ) ); ?>"><?php esc_html_e( 'Remove', 'paga' ); ?></button>
							<?php endif; ?>
						</dt>
						<dd>&minus;<?php echo wp_kses_post( wc_price( $cart->get_coupon_discount_amount( $pagapress_code, $cart->display_cart_ex_tax ) ) ); ?></dd>
					</div>
				<?php endforeach; ?>
				<?php foreach ( $cart->get_fees() as $pagapress_fee ) : ?>
					<div class="pagapress-sc__total pagapress-sc__total--fee">
						<dt><?php echo esc_html( $pagapress_fee->name ); ?></dt>
						<dd><?php echo wp_kses_post( wc_price( $cart->display_prices_including_tax() ? $pagapress_fee->total + $pagapress_fee->tax : $pagapress_fee->total ) ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
			<p class="pagapress-sc__note"><?php esc_html_e( 'Shipping and taxes are calculated at checkout.', 'paga' ); ?></p>

			<div class="pagapress-sc__actions">
				<a class="pagapress-btn pagapress-sc__checkout" href="<?php echo esc_url( $checkout_url ); ?>" data-focus-key="checkout"<?php echo 'drawer' === ( $checkout_mode ?? 'page' ) ? ' data-pagapress-sc-checkout' : ''; ?>><?php esc_html_e( 'Checkout', 'paga' ); ?></a>
				<?php if ( empty( $skip_cart ) ) : ?>
					<a class="pagapress-btn pagapress-btn--ghost pagapress-sc__viewcart" href="<?php echo esc_url( $cart_url ); ?>"><?php esc_html_e( 'View cart', 'paga' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
</div>
