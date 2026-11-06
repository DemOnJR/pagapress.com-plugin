<?php
/**
 * Bump slot wrapper. Always rendered (even empty) so checkout fragments can replace it.
 *
 * Override: yourtheme/pagapress/bumps/slot.php
 *
 * @var string $slot  Slot id (before_payment, after_order_review, before_customer_details, after_place_order, side_cart, block).
 * @var array  $cards Card variables (see bumps/bump.php).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */
?>
<div class="pagapress-bump-slot pagapress-bump-slot--<?php echo esc_attr( $slot ); ?>" data-slot="<?php echo esc_attr( $slot ); ?>">
	<?php if ( ! empty( $cards ) ) : ?>
		<div class="pagapress-bumps" role="group" aria-label="<?php echo esc_attr__( 'Special offers', 'pagapress' ); ?>">
			<?php
			foreach ( $cards as $card ) {
				\PagaPress\Templates::render( 'bumps/bump', array( 'card' => $card ) );
			}
			?>
		</div>
	<?php endif; ?>
</div>
