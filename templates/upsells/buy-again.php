<?php
/**
 * "Buy again" button: re-adds the order's items to the cart. Works without JavaScript (plain form POST).
 *
 * Override: yourtheme/pagapress/upsells/buy-again.php
 *
 * @var string    $action Endpoint URL.
 * @var array     $fields Hidden fields.
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<form class="pagapress-ty pagapress-buy-again" method="post" action="<?php echo esc_url( $action ); ?>" data-pagapress-endpoint="upsell_reorder">
	<?php foreach ( $fields as $pagapress_name => $pagapress_value ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $pagapress_name ); ?>" value="<?php echo esc_attr( (string) $pagapress_value ); ?>" />
	<?php endforeach; ?>
	<button type="submit" class="pagapress-btn pagapress-btn--ghost"><?php esc_html_e( 'Buy these items again', 'pagapress' ); ?></button>
</form>
