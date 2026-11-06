<?php
/**
 * Welcome / exit-intent coupon dialog (printed hidden in the footer; opened by assets/js/promotions/popup.js).
 *
 * Override: yourtheme/pagapress/promotions/popup.php. Keep the ids and data attributes.
 *
 * @var string $title        Title.
 * @var string $text         Text.
 * @var string $button       Submit label.
 * @var string $consent_mode notice | checkbox | none (from cart recovery).
 * @var string $consent_text Notice or checkbox label.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-promo-popup" id="pagapress-promo-popup" hidden>
	<div class="pagapress-promo-popup__overlay" data-pagapress-promo-close></div>
	<div class="pagapress-promo-popup__dialog" role="dialog" aria-modal="true" aria-labelledby="pagapress-promo-popup-title" aria-describedby="pagapress-promo-popup-text" tabindex="-1">
		<button type="button" class="pagapress-promo-popup__close" data-pagapress-promo-close aria-label="<?php echo esc_attr__( 'Close', 'pagapress' ); ?>">
			<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 20 20"><path d="M4 4l12 12M16 4L4 16" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>
		</button>
		<h2 class="pagapress-promo-popup__title" id="pagapress-promo-popup-title"><?php echo esc_html( $title ); ?></h2>
		<p class="pagapress-promo-popup__text" id="pagapress-promo-popup-text"><?php echo esc_html( $text ); ?></p>
		<form class="pagapress-promo-popup__form" novalidate>
			<label for="pagapress-promo-popup-email"><?php esc_html_e( 'Email address', 'pagapress' ); ?></label>
			<input type="email" id="pagapress-promo-popup-email" name="email" autocomplete="email" inputmode="email" required aria-describedby="pagapress-promo-popup-error" />
			<div class="pagapress-promo-popup__hp" aria-hidden="true">
				<label for="pagapress-promo-popup-hp"><?php esc_html_e( 'Leave this field empty', 'pagapress' ); ?></label>
				<input type="text" id="pagapress-promo-popup-hp" name="hp" tabindex="-1" autocomplete="off" />
			</div>
			<?php if ( 'checkbox' === $consent_mode ) : ?>
				<p class="pagapress-promo-popup__consent">
					<input type="checkbox" id="pagapress-promo-popup-consent" name="consent" value="1" />
					<label for="pagapress-promo-popup-consent"><?php echo esc_html( $consent_text ); ?></label>
				</p>
			<?php elseif ( 'notice' === $consent_mode && '' !== $consent_text ) : ?>
				<p class="pagapress-promo-popup__notice"><?php echo esc_html( $consent_text ); ?></p>
			<?php endif; ?>
			<p class="pagapress-promo-popup__error" id="pagapress-promo-popup-error" role="alert"></p>
			<button type="submit" class="pagapress-btn pagapress-promo-popup__submit"><?php echo esc_html( $button ); ?></button>
		</form>
		<div class="pagapress-promo-popup__done" hidden>
			<p class="pagapress-promo-popup__message" role="status"></p>
			<p class="pagapress-promo-popup__code-wrap"><code class="pagapress-promo-popup__code"></code></p>
			<button type="button" class="pagapress-btn pagapress-btn--ghost" data-pagapress-promo-close><?php esc_html_e( 'Continue shopping', 'pagapress' ); ?></button>
		</div>
	</div>
</div>
