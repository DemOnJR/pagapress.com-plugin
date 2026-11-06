<?php
/**
 * Optional account creation for guest orders (uses WooCommerce's own wc_create_new_customer()).
 *
 * Override: yourtheme/pagapress/upsells/account-prompt.php
 *
 * @var string    $action        Endpoint URL.
 * @var array     $fields        Hidden fields.
 * @var string    $email         Billing email.
 * @var bool      $need_password Whether the customer must choose a password.
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-ty pagapress-account" aria-labelledby="pagapress-account-title">
	<h2 class="pagapress-ty__title" id="pagapress-account-title"><?php esc_html_e( 'Save your details for next time', 'pagapress' ); ?></h2>
	<p>
		<?php
		/* translators: %s: email address */
		echo esc_html( sprintf( __( 'Create an account for %s to track this order and check out faster. Optional.', 'pagapress' ), $email ) );
		?>
	</p>
	<form method="post" action="<?php echo esc_url( $action ); ?>" data-pagapress-endpoint="upsell_account" class="pagapress-account__form">
		<?php foreach ( $fields as $pagapress_name => $pagapress_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $pagapress_name ); ?>" value="<?php echo esc_attr( (string) $pagapress_value ); ?>" />
		<?php endforeach; ?>
		<?php if ( $need_password ) : ?>
			<p class="pagapress-account__field">
				<label for="pagapress-account-password"><?php esc_html_e( 'Choose a password', 'pagapress' ); ?> <span aria-hidden="true">*</span></label>
				<input type="password" id="pagapress-account-password" name="password" autocomplete="new-password" required aria-required="true" minlength="8" />
			</p>
		<?php else : ?>
			<p class="pagapress-account__hint"><?php esc_html_e( 'We will email you a link to set your password.', 'pagapress' ); ?></p>
		<?php endif; ?>
		<button type="submit" class="pagapress-btn"><?php esc_html_e( 'Create account', 'pagapress' ); ?></button>
		<p class="pagapress-account__message" role="status" aria-live="polite"></p>
	</form>
</section>
