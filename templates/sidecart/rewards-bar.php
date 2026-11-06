<?php
/**
 * Rewards progress bar (drawer and cart/checkout pages).
 *
 * Override: yourtheme/pagapress/sidecart/rewards-bar.php
 *
 * @var array $state RewardsCalculator::evaluate() + titles + context (drawer|page).
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_unlocked = implode( ',', array_map( 'intval', $state['unlocked'] ) );
$pagapress_titles   = array();
foreach ( $state['tiers'] as $pagapress_tier ) {
	$pagapress_titles[ $pagapress_tier['index'] ] = $pagapress_tier['title'];
}
?>
<div class="pagapress-rewards pagapress-rewards--<?php echo esc_attr( $state['context'] ); ?><?php echo $state['complete'] ? ' is-complete' : ''; ?>" data-unlocked="<?php echo esc_attr( $pagapress_unlocked ); ?>" data-titles="<?php echo esc_attr( (string) wp_json_encode( $pagapress_titles ) ); ?>">
	<p class="pagapress-rewards__msg">
		<?php
		if ( $state['next'] ) {
			echo wp_kses_post(
				sprintf(
					/* translators: 1: remaining amount, 2: reward name */
					__( 'Spend %1$s more to unlock %2$s', 'pagapress' ),
					'<strong>' . wc_price( $state['remaining'] ) . '</strong>',
					'<strong>' . esc_html( $state['next']['title'] ) . '</strong>'
				)
			);
		} else {
			esc_html_e( 'You have unlocked all rewards!', 'pagapress' );
		}
		?>
	</p>
	<div class="pagapress-rewards__track" role="progressbar" aria-label="<?php echo esc_attr__( 'Rewards progress', 'pagapress' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) round( $state['progress'] ) ); ?>" aria-valuetext="<?php echo esc_attr( wp_strip_all_tags( wc_price( $state['amount'] ) ) . ' / ' . wp_strip_all_tags( wc_price( $state['max'] ) ) ); ?>">
		<span class="pagapress-rewards__fill" style="width:<?php echo esc_attr( (string) (float) $state['progress'] ); ?>%"></span>
		<?php foreach ( $state['tiers'] as $pagapress_tier ) : ?>
			<span class="pagapress-rewards__marker<?php echo $pagapress_tier['unlocked'] ? ' is-unlocked' : ''; ?>" style="left:<?php echo esc_attr( (string) (float) $pagapress_tier['position'] ); ?>%" aria-hidden="true"></span>
		<?php endforeach; ?>
	</div>
	<ol class="pagapress-rewards__tiers">
		<?php foreach ( $state['tiers'] as $pagapress_tier ) : ?>
			<li class="pagapress-rewards__tier pagapress-rewards__tier--<?php echo esc_attr( $pagapress_tier['type'] ); ?><?php echo $pagapress_tier['unlocked'] ? ' is-unlocked' : ''; ?>">
				<span class="pagapress-rewards__icon" aria-hidden="true"><?php echo $pagapress_tier['unlocked'] ? '&#10003;' : '&#9675;'; ?></span>
				<span class="pagapress-rewards__name"><?php echo esc_html( $pagapress_tier['title'] ); ?></span>
				<span class="pagapress-rewards__at"><?php echo wp_kses_post( wc_price( $pagapress_tier['amount'] ) ); ?></span>
				<span class="pagapress-sr-only"><?php echo esc_html( $pagapress_tier['unlocked'] ? __( 'Unlocked', 'pagapress' ) : __( 'Locked', 'pagapress' ) ); ?></span>
			</li>
		<?php endforeach; ?>
	</ol>
</div>
