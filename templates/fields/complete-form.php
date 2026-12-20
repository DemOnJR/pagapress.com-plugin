<?php
/**
 * Asked on the order confirmation page when an express-pay order skipped required checkout fields.
 *
 * Override: yourtheme/pagapress/fields/complete-form.php
 *
 * @var \WC_Order $order   Order.
 * @var array     $fields  key => WooCommerce form field args (required already set).
 * @var string    $action  Form action URL.
 * @var string    $status  '' | 'saved' | 'missing' (result of the last submit).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */
?>
<section class="pagapress-complete-fields" id="pagapress-complete-fields" aria-labelledby="pagapress-complete-fields-title">
	<h2 id="pagapress-complete-fields-title"><?php esc_html_e( 'One more thing we need for your order', 'pagapress' ); ?></h2>
	<p><?php esc_html_e( 'Your payment went through. Because you paid with an express button, we could not ask you this at checkout.', 'pagapress' ); ?></p>
	<?php if ( 'missing' === $status ) : ?>
		<p class="woocommerce-error" role="alert"><?php esc_html_e( 'Please fill in the fields below.', 'pagapress' ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( $action ); ?>" class="pagapress-complete-fields__form">
		<input type="hidden" name="action" value="pagapress_fields_complete" />
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
		<input type="hidden" name="order_key" value="<?php echo esc_attr( $order->get_order_key() ); ?>" />
		<?php wp_nonce_field( 'pagapress_fields_complete_' . $order->get_id(), 'pagapress_fields_nonce' ); ?>
		<?php
		foreach ( $fields as $key => $args ) {
			woocommerce_form_field( $key, $args, '' );
		}
		?>
		<p><button type="submit" class="button alt<?php echo esc_attr( function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>"><?php esc_html_e( 'Save details', 'pagapress' ); ?></button></p>
	</form>
</section>
