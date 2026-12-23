<?php
/**
 * "Change the date" below the delivery details of an order. Works without scripts.
 *
 * Override: yourtheme/pagapress/delivery/change-date.php
 *
 * @var \WC_Order $order   Order.
 * @var array     $choices [ ['label' => date or '', 'options' => [ value => label ]], ... ].
 * @var string    $until   Until when it can be changed.
 * @var array     $message [role, text] after a change, or empty.
 * @var bool      $open    Show the list right away.
 * @var string    $token   Proves that the form was shown to the customer.
 * @var string    $action  Field name of the button.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */

$field = 'pagapress-date-' . $order->get_id();
?>
<div class="pagapress-delivery-change">
	<?php if ( $message ) : ?>
		<p class="pagapress-delivery-change__message is-<?php echo esc_attr( $message[0] ); ?>" role="<?php echo esc_attr( $message[0] ); ?>"><?php echo esc_html( $message[1] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $until ) : ?>
		<details<?php echo $open ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Change the date', 'paga' ); ?></summary>
			<?php if ( $choices ) : ?>
				<form method="post">
					<label for="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'New date', 'paga' ); ?></label>
					<select id="<?php echo esc_attr( $field ); ?>" name="choice" required>
						<option value=""><?php esc_html_e( 'Choose…', 'paga' ); ?></option>
						<?php foreach ( $choices as $group ) : ?>
							<?php if ( '' !== $group['label'] ) : ?>
								<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
							<?php endif; ?>
							<?php foreach ( $group['options'] as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							<?php if ( '' !== $group['label'] ) : ?>
								</optgroup>
							<?php endif; ?>
						<?php endforeach; ?>
					</select>
					<input type="hidden" name="order" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
					<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>" />
					<?php wp_nonce_field( $action . $order->get_id(), '_wpnonce', false ); ?>
					<button type="submit" class="button wp-element-button" name="<?php echo esc_attr( $action ); ?>" value="1"><?php esc_html_e( 'Save the new date', 'paga' ); ?></button>
					<p class="pagapress-delivery-change__until"><?php echo esc_html( $until ); ?></p>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'There is no other date to choose right now. Please contact us.', 'paga' ); ?></p>
			<?php endif; ?>
		</details>
	<?php endif; ?>
</div>
