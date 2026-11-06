<?php
/**
 * Order status timeline on the thank-you page.
 *
 * Override: yourtheme/pagapress/upsells/timeline.php
 *
 * @var array     $stages [['key','state'=>'done'|'current'|'upcoming','label']].
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_state_labels = array(
	'done'     => __( 'completed', 'pagapress' ),
	'current'  => __( 'current step', 'pagapress' ),
	'upcoming' => __( 'upcoming', 'pagapress' ),
);
?>
<section class="pagapress-ty pagapress-timeline-wrap" aria-labelledby="pagapress-timeline-title">
	<h2 class="pagapress-ty__title" id="pagapress-timeline-title"><?php esc_html_e( 'Order progress', 'pagapress' ); ?></h2>
	<ol class="pagapress-timeline">
		<?php foreach ( $stages as $pagapress_stage ) : ?>
			<li class="pagapress-timeline__step is-<?php echo esc_attr( $pagapress_stage['state'] ); ?>"<?php echo 'current' === $pagapress_stage['state'] ? ' aria-current="step"' : ''; ?>>
				<span class="pagapress-timeline__dot" aria-hidden="true"></span>
				<span class="pagapress-timeline__label"><?php echo esc_html( $pagapress_stage['label'] ); ?></span>
				<span class="pagapress-sr-only">(<?php echo esc_html( $pagapress_state_labels[ $pagapress_stage['state'] ] ?? '' ); ?>)</span>
			</li>
		<?php endforeach; ?>
	</ol>
</section>
