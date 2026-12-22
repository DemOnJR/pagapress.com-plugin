<?php
/**
 * Admin: Checkout field editor screen. The editor UI is built by assets/js/fields/admin.js;
 * on submit it serializes the editor into JSON (pagapress_fields_json), sanitized server-side.
 *
 * @var bool  $saved   Show the saved notice.
 * @var string[] $block_unsupported Labels of custom fields whose display rules do not run on the Checkout block.
 * @var array $express {labels: string[] required custom fields, mode: 'collect'|'strict'}.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-fields-admin">

	<?php if ( $saved ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Fields saved.', 'paga' ); ?></p></div>
	<?php endif; ?>

	<?php if ( ! empty( $express['labels'] ) ) : ?>
		<div class="notice notice-<?php echo 'strict' === $express['mode'] ? 'warning' : 'info'; ?> inline pagapress-fields-express"><p>
			<strong><?php esc_html_e( 'Express pay and required fields', 'paga' ); ?></strong><br />
			<?php
			/* translators: %s: list of field labels */
			echo esc_html( sprintf( __( 'Apple Pay, Google Pay and similar buttons (Stripe or WooPayments) pay from their own sheet and cannot show these required fields: %s.', 'paga' ), implode( ', ', $express['labels'] ) ) );
			echo ' ';
			if ( 'strict' === $express['mode'] ) {
				esc_html_e( 'You chose to keep them required, so an express payment fails when they are empty.', 'paga' );
			} else {
				esc_html_e( 'Paga lets those orders through, asks the customer for the answers on the order confirmation page and flags the order until they answer.', 'paga' );
			}
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=pagapress-fields&tab=settings' ) ); ?>"><?php esc_html_e( 'Change this in Settings', 'paga' ); ?></a>
		</p></div>
	<?php endif; ?>

	<?php if ( \PagaPress\Context::is_block_checkout() ) : ?>
		<div class="notice notice-info inline pagapress-fe__legend"><p>
			<?php
			if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
				echo '<strong>' . esc_html__( 'Your checkout page uses the Checkout block.', 'paga' ) . '</strong> ';
				echo '<span class="pagapress-fe__only" aria-hidden="true">&dagger;</span> ';
				esc_html_e( 'marks what it ignores. On WooCommerce\'s address fields it follows the label and Required (the Billing tab counts for both addresses). Your own fields are added to it.', 'paga' );
				if ( ! empty( $block_unsupported ) ) {
					echo ' <strong>';
					/* translators: %s: list of field labels */
					echo esc_html( sprintf( __( 'Rules that cannot run on the block (the field stays visible and optional there): %s.', 'paga' ), implode( ', ', $block_unsupported ) ) );
					echo '</strong>';
				}
			} else {
				esc_html_e( 'Your checkout page uses the Checkout block. This editor only applies to the classic [woocommerce_checkout] checkout. Update WooCommerce to 8.9 or later to add custom fields to the block.', 'paga' );
			}
			?>
		</p></div>
	<?php endif; ?>

	<p class="description">
		<?php esc_html_e( 'Drag fields with the handle, or use the up and down buttons, to reorder. Fields added by other plugins are listed too and are never removed unless you tick Hide.', 'paga' ); ?>
	</p>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="pagapress-fields-form">
		<?php wp_nonce_field( 'pagapress_save_fields' ); ?>
		<input type="hidden" name="action" value="pagapress_save_fields" />
		<input type="hidden" name="pagapress_fields_json" id="pagapress-fields-json" value="" />

		<div id="pagapress-fields-editor" class="pagapress-fe">
			<noscript><p><?php esc_html_e( 'The field editor needs JavaScript.', 'paga' ); ?></p></noscript>
		</div>

		<div class="pagapress-fe__live pagapress-sr-only screen-reader-text" aria-live="polite" id="pagapress-fe-live"></div>

		<p class="submit">
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Save fields', 'paga' ); ?></button>
			<button type="submit" class="button" name="pagapress_fields_reset" value="1" onclick="return window.confirm(<?php echo esc_attr( wp_json_encode( __( 'Reset all field changes and delete custom fields?', 'paga' ) ) ); ?>);"><?php esc_html_e( 'Reset to WooCommerce defaults', 'paga' ); ?></button>
		</p>
	</form>
</div>
