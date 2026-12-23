<?php
/**
 * Affiliate registration form ([pagapress_affiliate_register] and My Account → Affiliate).
 *
 * Override: yourtheme/pagapress/affiliates/register.php
 *
 * @var bool     $logged_in
 * @var bool     $allow_guest
 * @var string   $login_url
 * @var string   $terms_text
 * @var string   $terms_url
 * @var string[] $errors
 * @var array    $values      email, first_name, payout_email, website, promotion.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-aff-register" aria-labelledby="pagapress-aff-register-title">
	<h2 id="pagapress-aff-register-title"><?php esc_html_e( 'Become an affiliate', 'paga' ); ?></h2>
	<p><?php esc_html_e( 'Earn a commission on every order you refer with your personal link or coupon code.', 'paga' ); ?></p>

	<?php if ( ! $logged_in && ! $allow_guest ) : ?>
		<p><a class="button" href="<?php echo esc_url( $login_url ); ?>"><?php esc_html_e( 'Log in to apply', 'paga' ); ?></a></p>
	<?php else : ?>
		<?php if ( $errors ) : ?>
			<div class="woocommerce-error pagapress-aff-errors" role="alert" tabindex="-1">
				<ul>
					<?php foreach ( $errors as $pagapress_error ) : ?>
						<li><?php echo esc_html( $pagapress_error ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<form method="post" class="pagapress-aff-form" novalidate>
			<?php wp_nonce_field( 'pagapress_aff_register', 'pagapress_aff_nonce' ); ?>
			<input type="hidden" name="pagapress_aff_register" value="1" />
			<p class="pagapress-aff-hp" aria-hidden="true">
				<label for="pagapress-aff-hp"><?php esc_html_e( 'Leave this field empty', 'paga' ); ?></label>
				<input type="text" id="pagapress-aff-hp" name="pagapress_aff_hp" value="" tabindex="-1" autocomplete="off" />
			</p>

			<?php if ( ! $logged_in ) : ?>
				<p class="form-row form-row-wide">
					<label for="pagapress-aff-email"><?php esc_html_e( 'Email address', 'paga' ); ?> <span class="required" aria-hidden="true">*</span></label>
					<input type="email" class="input-text" id="pagapress-aff-email" name="pagapress_aff_email" dir="ltr" autocomplete="email" required aria-required="true" value="<?php echo esc_attr( $values['email'] ); ?>" />
				</p>
				<p class="form-row form-row-wide">
					<label for="pagapress-aff-first-name"><?php esc_html_e( 'First name', 'paga' ); ?></label>
					<input type="text" class="input-text" id="pagapress-aff-first-name" name="pagapress_aff_first_name" autocomplete="given-name" value="<?php echo esc_attr( $values['first_name'] ); ?>" />
				</p>
				<p class="pagapress-aff-note">
					<?php esc_html_e( 'We create a customer account for you and email you a link to set your password.', 'paga' ); ?>
					<a href="<?php echo esc_url( $login_url ); ?>"><?php esc_html_e( 'Already have an account? Log in first.', 'paga' ); ?></a>
				</p>
			<?php endif; ?>

			<p class="form-row form-row-wide">
				<label for="pagapress-aff-payout-email"><?php esc_html_e( 'PayPal email', 'paga' ); ?></label>
				<input type="email" class="input-text" id="pagapress-aff-payout-email" name="pagapress_aff_payout_email" dir="ltr" autocomplete="email" aria-describedby="pagapress-aff-payout-help" value="<?php echo esc_attr( $values['payout_email'] ); ?>" />
				<span class="description" id="pagapress-aff-payout-help"><?php esc_html_e( 'Optional. Defaults to your account email.', 'paga' ); ?></span>
			</p>
			<p class="form-row form-row-wide">
				<label for="pagapress-aff-website"><?php esc_html_e( 'Website or social profile', 'paga' ); ?></label>
				<input type="url" class="input-text" id="pagapress-aff-website" name="pagapress_aff_website" dir="ltr" autocomplete="url" value="<?php echo esc_attr( $values['website'] ); ?>" />
			</p>
			<p class="form-row form-row-wide">
				<label for="pagapress-aff-promotion"><?php esc_html_e( 'How will you promote us?', 'paga' ); ?></label>
				<textarea class="input-text" id="pagapress-aff-promotion" name="pagapress_aff_promotion" rows="3"><?php echo esc_textarea( $values['promotion'] ); ?></textarea>
			</p>
			<p class="form-row form-row-wide pagapress-aff-terms">
				<input type="checkbox" id="pagapress-aff-terms" name="pagapress_aff_terms" value="1" required aria-required="true" />
				<label for="pagapress-aff-terms">
					<?php echo esc_html( $terms_text ); ?>
					<?php if ( $terms_url ) : ?>
						(<a href="<?php echo esc_url( $terms_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'read the terms', 'paga' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'paga' ); ?></span></a>)
					<?php endif; ?>
					<span class="required" aria-hidden="true">*</span>
				</label>
			</p>
			<p><button type="submit" class="button pagapress-aff-submit"><?php esc_html_e( 'Apply', 'paga' ); ?></button></p>
		</form>
	<?php endif; ?>
</section>
