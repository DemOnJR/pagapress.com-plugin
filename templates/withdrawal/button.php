<?php
/**
 * The withdrawal button below an order, and what was sent already.
 *
 * Override: yourtheme/pagapress/withdrawal/button.php
 *
 * @var string   $url   Address of the form, '' when nothing is left to withdraw from.
 * @var string   $label Text of the button.
 * @var string[] $sent  Dates of the withdrawals sent for this order.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */
?>
<div class="pagapress-withdrawal-order">
	<?php foreach ( $sent as $when ) : ?>
		<?php /* translators: %s: date and time */ ?>
		<p><?php echo esc_html( sprintf( __( 'We received your withdrawal on %s.', 'paga' ), $when ) ); ?></p>
	<?php endforeach; ?>
	<?php if ( '' !== $url ) : ?>
		<p><a class="button wp-element-button" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a></p>
	<?php endif; ?>
</div>
