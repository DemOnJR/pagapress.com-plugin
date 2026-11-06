<?php
/**
 * Admin: Checkout field editor screen. The editor UI is built by assets/js/fields/admin.js;
 * on submit it serializes the editor into JSON (pagapress_fields_json), sanitized server-side.
 *
 * @var bool $saved Show the saved notice.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap pagapress-admin pagapress-fields-admin">
	<h1><?php esc_html_e( 'Checkout fields', 'pagapress' ); ?></h1>

	<?php if ( $saved ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Fields saved.', 'pagapress' ); ?></p></div>
	<?php endif; ?>

	<?php if ( \PagaPress\Context::is_block_checkout() ) : ?>
		<div class="notice notice-info inline"><p>
			<?php
			if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
				esc_html_e( 'Your checkout page uses the Checkout block. Edits to existing fields, ordering, widths and conditional rules only apply to the classic checkout. Custom fields are added to the block through WooCommerce\'s additional checkout fields API (billing fields appear in the Contact section, shipping fields in the address forms, order fields in Additional information).', 'pagapress' );
			} else {
				esc_html_e( 'Your checkout page uses the Checkout block. This editor only applies to the classic [woocommerce_checkout] checkout. Update WooCommerce to 8.9 or later to add custom fields to the block.', 'pagapress' );
			}
			?>
		</p></div>
	<?php endif; ?>

	<p class="description">
		<?php esc_html_e( 'Drag fields with the handle, or use the up and down buttons, to reorder. Fields added by other plugins are listed too and are never removed unless you tick Hide.', 'pagapress' ); ?>
	</p>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="pagapress-fields-form">
		<?php wp_nonce_field( 'pagapress_save_fields' ); ?>
		<input type="hidden" name="action" value="pagapress_save_fields" />
		<input type="hidden" name="pagapress_fields_json" id="pagapress-fields-json" value="" />

		<div id="pagapress-fields-editor" class="pagapress-fe">
			<noscript><p><?php esc_html_e( 'The field editor needs JavaScript.', 'pagapress' ); ?></p></noscript>
		</div>

		<div class="pagapress-fe__live pagapress-sr-only screen-reader-text" aria-live="polite" id="pagapress-fe-live"></div>

		<p class="submit">
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Save fields', 'pagapress' ); ?></button>
			<button type="submit" class="button" name="pagapress_fields_reset" value="1" onclick="return window.confirm(<?php echo esc_attr( wp_json_encode( __( 'Reset all field changes and delete custom fields?', 'pagapress' ) ) ); ?>);"><?php esc_html_e( 'Reset to WooCommerce defaults', 'pagapress' ); ?></button>
		</p>
	</form>
</div>
