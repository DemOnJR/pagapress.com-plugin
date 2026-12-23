<?php
/**
 * The list of options (size, colour) in an order bump or an after-purchase offer.
 *
 * Override: yourtheme/pagapress/offer-choice.php
 *
 * @var array $choice   {id, label, options: value => text, chosen}
 * @var bool  $required Whether the form needs it. An order bump asks only when it is ticked.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="pagapress-choice">
	<label class="pagapress-choice__label" for="<?php echo esc_attr( $choice['id'] ); ?>"><?php echo esc_html( $choice['label'] ); ?></label>
	<select class="pagapress-choice__select" id="<?php echo esc_attr( $choice['id'] ); ?>" name="choice" autocomplete="off"<?php echo $required ? ' required' : ''; ?>>
		<?php if ( '' === $choice['chosen'] ) : ?>
			<option value=""><?php esc_html_e( 'Choose an option', 'paga' ); ?></option>
		<?php endif; ?>
		<?php foreach ( $choice['options'] as $pagapress_value => $pagapress_text ) : ?>
			<option value="<?php echo esc_attr( (string) $pagapress_value ); ?>" <?php selected( $choice['chosen'], (string) $pagapress_value ); ?>><?php echo esc_html( $pagapress_text ); ?></option>
		<?php endforeach; ?>
	</select>
</div>
