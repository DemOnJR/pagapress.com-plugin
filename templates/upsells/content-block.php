<?php
/**
 * Rule-based thank-you content block.
 *
 * Override: yourtheme/pagapress/upsells/content-block.php
 *
 * @var array     $block Block (id, title, heading, html, position, priority, conditions).
 * @var string    $html  Block HTML (merge tags replaced; passed through wp_kses_post here).
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_id = 'pagapress-cb-' . sanitize_html_class( (string) $block['id'] );
?>
<section class="pagapress-ty pagapress-content-block pagapress-content-block--<?php echo esc_attr( $block['position'] ); ?>" id="<?php echo esc_attr( $pagapress_id ); ?>"<?php echo '' !== $block['heading'] ? ' aria-labelledby="' . esc_attr( $pagapress_id ) . '-title"' : ''; ?>>
	<?php if ( '' !== $block['heading'] ) : ?>
		<h2 class="pagapress-ty__title" id="<?php echo esc_attr( $pagapress_id ); ?>-title"><?php echo esc_html( $block['heading'] ); ?></h2>
	<?php endif; ?>
	<div class="pagapress-content-block__content"><?php echo wp_kses_post( wpautop( $html ) ); ?></div>
</section>
