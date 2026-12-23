<?php
/**
 * One order bump: an accessible checkbox card.
 *
 * Override: yourtheme/pagapress/bumps/bump.php
 *
 * @var array $card {id, slot, input_id, checked, headline, description, label, image, name, price, base, price_html, base_html, product, config, choice: null or the size or colour to choose (see offer-choice.php), from: the price is the lowest of several}
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_desc_id = $card['input_id'] . '-desc';
?>
<div class="pagapress-bump<?php echo $card['checked'] ? ' is-checked' : ''; ?>" data-bump-id="<?php echo esc_attr( (string) $card['id'] ); ?>" data-slot="<?php echo esc_attr( $card['slot'] ); ?>">
	<?php if ( $card['image'] ) : ?>
		<div class="pagapress-bump__media"><?php echo wp_kses_post( $card['image'] ); ?></div>
	<?php endif; ?>
	<div class="pagapress-bump__body">
		<p class="pagapress-bump__headline"><?php echo esc_html( $card['headline'] ); ?></p>
		<div class="pagapress-bump__desc" id="<?php echo esc_attr( $pagapress_desc_id ); ?>">
			<?php if ( $card['description'] ) : ?>
				<div class="pagapress-bump__text"><?php echo wp_kses_post( wpautop( $card['description'] ) ); ?></div>
			<?php endif; ?>
			<p class="pagapress-bump__price">
				<?php if ( $card['base_html'] ) : ?>
					<del aria-hidden="true"><?php echo wp_kses_post( $card['base_html'] ); ?></del>
					<span class="pagapress-sr-only">
						<?php
						/* translators: 1: original price, 2: offer price */
						echo esc_html( sprintf( empty( $card['from'] ) ? __( 'Regular price %1$s, offer price %2$s', 'paga' ) : /* translators: 1: lowest original price, 2: lowest offer price */ __( 'Regular price from %1$s, offer price from %2$s', 'paga' ), wp_strip_all_tags( $card['base_html'] ), wp_strip_all_tags( $card['price_html'] ) ) );
						?>
					</span>
					<ins aria-hidden="true"><?php echo empty( $card['from'] ) ? '' : esc_html_x( 'From', 'before the lowest price', 'paga' ) . ' '; ?><?php echo wp_kses_post( $card['price_html'] ); ?></ins>
				<?php else : ?>
					<?php echo empty( $card['from'] ) ? '' : esc_html_x( 'From', 'before the lowest price', 'paga' ) . ' '; ?><?php echo wp_kses_post( $card['price_html'] ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
		if ( ! empty( $card['choice'] ) ) {
			\PagaPress\Templates::render( 'offer-choice', array( 'choice' => $card['choice'], 'required' => false ) );
		}
		?>
		<div class="pagapress-bump__control">
			<input type="checkbox" class="pagapress-bump__input" id="<?php echo esc_attr( $card['input_id'] ); ?>" value="1" data-bump-id="<?php echo esc_attr( (string) $card['id'] ); ?>" aria-describedby="<?php echo esc_attr( $pagapress_desc_id ); ?>" <?php checked( $card['checked'] ); ?> />
			<label for="<?php echo esc_attr( $card['input_id'] ); ?>" class="pagapress-bump__label"><?php echo esc_html( $card['label'] ); ?></label>
		</div>
	</div>
</div>
