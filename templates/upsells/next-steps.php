<?php
/**
 * "What happens next" block.
 *
 * Override: yourtheme/pagapress/upsells/next-steps.php
 *
 * @var string    $html  Merchant HTML (already passed through wp_kses_post).
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-ty pagapress-next-steps" aria-labelledby="pagapress-next-title">
	<h2 class="pagapress-ty__title" id="pagapress-next-title"><?php esc_html_e( 'What happens next', 'pagapress' ); ?></h2>
	<div class="pagapress-next-steps__content"><?php echo wp_kses_post( wpautop( $html ) ); ?></div>
</section>
