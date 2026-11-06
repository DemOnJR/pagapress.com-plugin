<?php
/**
 * Express checkout slot above the checkout form. Content comes only from callbacks on
 * `pagapress_checkout_express`; gateway buttons rendered elsewhere by gateways are never moved.
 *
 * Override: yourtheme/pagapress/checkout/express.php
 *
 * @var string           $title    Heading.
 * @var WC_Checkout|null $checkout Checkout object.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-express"<?php echo '' !== $title ? ' aria-labelledby="pagapress-express-title"' : ''; ?>>
	<?php if ( '' !== $title ) : ?>
		<h2 class="pagapress-express__title" id="pagapress-express-title"><?php echo esc_html( $title ); ?></h2>
	<?php endif; ?>
	<div class="pagapress-express__buttons">
		<?php do_action( 'pagapress_checkout_express', $checkout ); ?>
	</div>
	<p class="pagapress-express__or"><span><?php esc_html_e( 'Or continue below', 'pagapress' ); ?></span></p>
</section>
