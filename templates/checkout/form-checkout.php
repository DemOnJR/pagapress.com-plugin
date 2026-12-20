<?php
/**
 * Paga checkout form (one-page / multi-step).
 *
 * Replaces woocommerce/templates/checkout/form-checkout.php (via woocommerce_locate_template) but keeps
 * EVERY standard WooCommerce hook, in the original order, plus the form name/class/action, so gateways,
 * shipping and field plugins work unchanged. Multi-step is progressive enhancement: without JS all
 * sections are visible as a normal one-page checkout.
 *
 * Override: copy to yourtheme/pagapress/checkout/form-checkout.php.
 * Keep all do_action() calls when overriding.
 *
 * Available: $checkout (WC_Checkout, from Woo).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own checkout template hooks, kept as in the template this file replaces.

$pagapress_vars   = \PagaPress\Modules\Checkout\Module::form_vars();
$pagapress_layout = $pagapress_vars['layout'];
$pagapress_multi  = 'multi-step' === $pagapress_layout;
$pagapress_steps  = $pagapress_vars['steps'];
$pagapress_keys   = array_keys( $pagapress_steps );

do_action( 'woocommerce_before_checkout_form', $checkout );

// If checkout registration is disabled and not logged in, the user cannot checkout.
if ( ! $checkout->is_registration_enabled() && $checkout->is_registration_required() && ! is_user_logged_in() ) {
	echo esc_html( apply_filters( 'woocommerce_checkout_must_be_logged_in_message', __( 'You must be logged in to checkout.', 'paga' ) ) );
	return;
}

\PagaPress\Modules\Checkout\Module::render_express( $checkout );

/**
 * Before the PagaPress checkout form markup (after Woo's woocommerce_before_checkout_form).
 *
 * @param string $layout one-page | multi-step.
 */
do_action( 'pagapress_checkout_before_form', $pagapress_layout );
?>

<form name="checkout" method="post" class="checkout woocommerce-checkout pagapress-form pagapress-form--<?php echo esc_attr( $pagapress_layout ); ?><?php echo $pagapress_vars['sticky'] ? ' pagapress-form--sticky' : ''; ?>" action="<?php echo esc_url( wc_get_checkout_url() ); ?>" enctype="multipart/form-data" aria-label="<?php echo esc_attr__( 'Checkout', 'paga' ); ?>" data-pagapress-layout="<?php echo esc_attr( $pagapress_layout ); ?>">

	<div class="pagapress-form__main">

		<?php
		if ( $pagapress_multi ) {
			\PagaPress\Templates::render( 'checkout/stepper', array( 'steps' => $pagapress_steps ) );
		}
		?>

		<?php if ( $checkout->get_checkout_fields() ) : ?>

			<?php do_action( 'woocommerce_checkout_before_customer_details' ); ?>

			<div class="col2-set" id="customer_details">
				<div class="col-1" data-pagapress-panel="information">
					<?php if ( $pagapress_multi ) : ?>
						<h2 class="pagapress-step-title" id="pagapress-step-title-information" tabindex="-1"><?php echo esc_html( $pagapress_steps['information'] ?? '' ); ?></h2>
					<?php endif; ?>

					<?php do_action( 'woocommerce_checkout_billing' ); ?>

					<?php if ( $pagapress_multi ) : ?>
						<div class="pagapress-step-nav" hidden>
							<button type="button" class="pagapress-btn pagapress-step-next" data-pagapress-next="shipping"><?php echo esc_html( sprintf( /* translators: %s: next step name. */ __( 'Continue to %s', 'paga' ), $pagapress_steps['shipping'] ?? '' ) ); ?></button>
						</div>
					<?php endif; ?>
				</div>

				<div class="col-2" data-pagapress-panel="shipping">
					<?php if ( $pagapress_multi ) : ?>
						<h2 class="pagapress-step-title" id="pagapress-step-title-shipping" tabindex="-1"><?php echo esc_html( $pagapress_steps['shipping'] ?? '' ); ?></h2>
					<?php endif; ?>

					<?php do_action( 'woocommerce_checkout_shipping' ); ?>

					<?php if ( $pagapress_multi ) : ?>
						<div class="pagapress-step-nav" hidden>
							<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-step-back" data-pagapress-back="information"><?php esc_html_e( 'Back', 'paga' ); ?></button>
							<button type="button" class="pagapress-btn pagapress-step-next" data-pagapress-next="payment"><?php echo esc_html( sprintf( /* translators: %s: next step name. */ __( 'Continue to %s', 'paga' ), $pagapress_steps['payment'] ?? '' ) ); ?></button>
						</div>
					<?php endif; ?>
				</div>
			</div>

			<?php do_action( 'woocommerce_checkout_after_customer_details' ); ?>

		<?php endif; ?>

		<?php if ( $pagapress_multi ) : ?>
			<section class="pagapress-recap" data-pagapress-panel="payment" aria-labelledby="pagapress-step-title-payment" hidden>
				<h2 class="pagapress-step-title" id="pagapress-step-title-payment" tabindex="-1"><?php echo esc_html( $pagapress_steps['payment'] ?? '' ); ?></h2>
				<dl class="pagapress-recap__list"></dl>
				<p class="pagapress-recap__hint"><?php esc_html_e( 'Choose a payment method in the order summary and place your order.', 'paga' ); ?></p>
				<div class="pagapress-step-nav">
					<button type="button" class="pagapress-btn pagapress-btn--ghost pagapress-step-back" data-pagapress-back="shipping"><?php esc_html_e( 'Back', 'paga' ); ?></button>
				</div>
			</section>
		<?php endif; ?>

	</div>

	<div class="pagapress-form__summary" id="pagapress-summary">

		<?php if ( $pagapress_vars['mobile_toggle'] ) : ?>
			<button type="button" class="pagapress-summary-toggle" aria-expanded="true" aria-controls="order_review" hidden>
				<span class="pagapress-summary-toggle__label"><?php esc_html_e( 'Show order summary', 'paga' ); ?></span>
				<span class="pagapress-summary-toggle__total"></span>
			</button>
		<?php endif; ?>

		<?php do_action( 'woocommerce_checkout_before_order_review_heading' ); ?>

		<h3 id="order_review_heading"><?php esc_html_e( 'Your order', 'paga' ); ?></h3>

		<?php do_action( 'woocommerce_checkout_before_order_review' ); ?>

		<div id="order_review" class="woocommerce-checkout-review-order">
			<?php do_action( 'woocommerce_checkout_order_review' ); ?>
		</div>

		<?php do_action( 'woocommerce_checkout_after_order_review' ); ?>

	</div>

</form>

<?php do_action( 'woocommerce_after_checkout_form', $checkout ); ?>
