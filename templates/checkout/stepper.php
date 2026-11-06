<?php
/**
 * Multi-step progress indicator. Hidden until JS enhances the form.
 *
 * Override: yourtheme/pagapress/checkout/stepper.php
 *
 * @var array $steps key => label (information, shipping, payment).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_i = 0;
?>
<nav class="pagapress-stepper" aria-label="<?php esc_attr_e( 'Checkout progress', 'pagapress' ); ?>" hidden>
	<ol class="pagapress-stepper__list">
		<?php foreach ( $steps as $pagapress_key => $pagapress_label ) : ?>
			<?php $pagapress_i++; ?>
			<li class="pagapress-stepper__item" data-pagapress-step-item="<?php echo esc_attr( $pagapress_key ); ?>">
				<button type="button" class="pagapress-stepper__btn" data-pagapress-goto="<?php echo esc_attr( $pagapress_key ); ?>">
					<span class="pagapress-stepper__num" aria-hidden="true"><?php echo (int) $pagapress_i; ?></span>
					<span class="pagapress-stepper__label"><?php echo esc_html( $pagapress_label ); ?></span>
					<span class="pagapress-sr-only pagapress-stepper__state"></span>
				</button>
			</li>
		<?php endforeach; ?>
	</ol>
</nav>
