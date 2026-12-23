<?php
/**
 * Email capture popup (exit intent / after add to cart). Hidden until the JS opens it.
 *
 * Override: yourtheme/pagapress/recovery/popup.php
 *
 * @var string $title
 * @var string $text
 * @var string $button
 * @var string $consent_mode notice|checkbox|none
 * @var string $consent_text
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-rc-popup" id="pagapress-rc-popup" hidden>
	<div class="pagapress-rc-popup__backdrop" data-pagapress-rc-close></div>
	<div class="pagapress-rc-popup__dialog" role="dialog" aria-modal="true" aria-labelledby="pagapress-rc-popup-title" aria-describedby="pagapress-rc-popup-text" tabindex="-1">
		<button type="button" class="pagapress-rc-popup__close" data-pagapress-rc-close aria-label="<?php esc_attr_e( 'Close', 'paga' ); ?>">
			<span aria-hidden="true">&times;</span>
		</button>
		<h2 class="pagapress-rc-popup__title" id="pagapress-rc-popup-title"><?php echo esc_html( $title ); ?></h2>
		<p class="pagapress-rc-popup__text" id="pagapress-rc-popup-text"><?php echo esc_html( $text ); ?></p>
		<form class="pagapress-rc-popup__form" novalidate>
			<label class="pagapress-rc-popup__label" for="pagapress-rc-popup-email"><?php esc_html_e( 'Email address', 'paga' ); ?></label>
			<input type="email" id="pagapress-rc-popup-email" name="email" autocomplete="email" inputmode="email" required aria-describedby="pagapress-rc-popup-hint" />
			<div class="pagapress-rc-hint" id="pagapress-rc-popup-hint" aria-live="polite"></div>
			<div class="pagapress-rc-hp" aria-hidden="true">
				<label for="pagapress-rc-popup-hp"><?php esc_html_e( 'Leave this field empty', 'paga' ); ?></label>
				<input type="text" id="pagapress-rc-popup-hp" name="pagapress_rc_hp" tabindex="-1" autocomplete="off" />
			</div>
			<?php if ( 'checkbox' === $consent_mode ) : ?>
				<p class="pagapress-rc-consent">
					<input type="checkbox" id="pagapress-rc-popup-consent" name="consent" value="1" required />
					<label for="pagapress-rc-popup-consent"><?php echo esc_html( $consent_text ); ?></label>
				</p>
			<?php elseif ( 'notice' === $consent_mode && '' !== $consent_text ) : ?>
				<p class="pagapress-rc-consent pagapress-rc-consent--notice"><?php echo esc_html( $consent_text ); ?></p>
			<?php endif; ?>
			<button type="submit" class="pagapress-btn pagapress-rc-popup__submit"><?php echo esc_html( $button ); ?></button>
			<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-rc-popup__dismiss" data-pagapress-rc-close><?php echo esc_html_x( 'No thanks', 'cart recovery popup', 'paga' ); ?></button>
		</form>
	</div>
</div>
