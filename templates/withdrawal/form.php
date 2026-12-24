<?php
/**
 * The form to withdraw from an order. Works without scripts.
 *
 * Override: yourtheme/pagapress/withdrawal/form.php
 *
 * @var \WC_Order|null $order   Order of the link, or null: then its number is asked for.
 * @var array[]        $lines   Line id => [ text, name, left: how many can go, state: open | done | excluded ].
 * @var string         $state   State of the order.
 * @var string         $note    A sentence about that state.
 * @var bool           $closed  No form for this order.
 * @var string[]       $orders  Orders of the customer who is signed in: address => text.
 * @var array          $values  name, email, order, items, qty (line id => how many), note.
 * @var string[]       $errors  Field => what is wrong.
 * @var string         $message Why nothing was sent.
 * @var string         $ref     Signed reference of the order.
 * @var string         $once    Mark of this form: the same form sent twice counts once.
 * @var string         $action  Field name of the button.
 * @var string         $confirm Text of the button.
 * @var string         $contact Email address of the shop.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */

$pagapress_field = static function ( string $key, string $label, string $type, string $complete ) use ( $values, $errors ) {
	$id  = 'paga-withdraw-' . $key;
	$bad = $errors[ $key ] ?? '';
	echo '<p class="pagapress-withdrawal__field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
	echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="paga_' . esc_attr( $key ) . '" value="' . esc_attr( $values[ $key ] ) . '" autocomplete="' . esc_attr( $complete ) . '" required' . ( '' !== $bad ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error"' : '' ) . ' />';
	if ( '' !== $bad ) {
		echo '<span class="pagapress-withdrawal__error" id="' . esc_attr( $id ) . '-error">' . esc_html( $bad ) . '</span>';
	}
	echo '</p>';
};
?>
<div class="pagapress-withdrawal" id="paga-withdraw">
	<?php if ( '' !== $message || $errors ) : ?>
		<div class="pagapress-withdrawal__message is-alert" role="alert"><p><?php echo esc_html( '' !== $message ? $message : __( 'Nothing was sent yet. Please check what is marked below.', 'paga' ) ); ?></p></div>
	<?php endif; ?>
	<?php if ( '' !== $note ) : ?>
		<p><?php echo esc_html( $note ); ?></p>
	<?php endif; ?>
	<?php if ( $closed ) : ?>
		<?php /* translators: %s: email address */ ?>
		<p><?php echo esc_html( sprintf( __( 'Questions? Write to %s.', 'paga' ), $contact ) ); ?></p>
	<?php else : ?>
		<?php if ( $orders ) : ?>
			<p><strong><?php esc_html_e( 'Choose your order', 'paga' ); ?></strong></p>
			<ul class="pagapress-withdrawal__orders">
				<?php foreach ( $orders as $url => $text ) : ?>
					<li><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $text ); ?></a></li>
				<?php endforeach; ?>
			</ul>
			<p><strong><?php esc_html_e( 'Another order', 'paga' ); ?></strong></p>
		<?php elseif ( ! $order ) : ?>
			<p><?php esc_html_e( 'You can withdraw from your order here. You do not have to give a reason, and you get a confirmation by email.', 'paga' ); ?></p>
		<?php endif; ?>
		<form method="post" action="#paga-withdraw">
			<?php if ( $order ) : ?>
				<fieldset class="pagapress-withdrawal__items"<?php echo isset( $errors['items'] ) ? ' aria-describedby="paga-withdraw-items-error"' : ''; ?>>
					<?php /* translators: %s: order number */ ?>
					<legend><?php echo esc_html( sprintf( __( 'Order %s: what do you withdraw from?', 'paga' ), $order->get_order_number() ) ); ?></legend>
					<?php foreach ( $lines as $id => $line ) : ?>
						<label>
							<input type="checkbox" name="paga_items[]" value="<?php echo esc_attr( (string) $id ); ?>" <?php checked( 'open' === $line['state'] && in_array( $id, $values['items'], true ) ); ?> <?php disabled( 'open' !== $line['state'] ); ?> />
							<span><?php echo esc_html( $line['text'] ); ?><?php echo 'done' === $line['state'] ? ' (' . esc_html__( 'already sent', 'paga' ) . ')' : ( 'excluded' === $line['state'] ? ' (' . esc_html__( 'no right of withdrawal', 'paga' ) . ')' : '' ); ?></span>
						</label>
						<?php if ( 'open' === $line['state'] && $line['left'] > 1 ) : ?>
							<p class="pagapress-withdrawal__qty">
								<label for="paga-withdraw-qty-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'How many?', 'paga' ); ?><span class="screen-reader-text"> <?php echo esc_html( $line['name'] ); ?></span></label>
								<input type="number" id="paga-withdraw-qty-<?php echo esc_attr( (string) $id ); ?>" name="paga_qty[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( (string) ( $values['qty'][ $id ] ?? $line['left'] ) ); ?>" min="0" max="<?php echo esc_attr( (string) $line['left'] ); ?>" step="any" />
							</p>
						<?php endif; ?>
					<?php endforeach; ?>
					<?php if ( isset( $errors['items'] ) ) : ?>
						<span class="pagapress-withdrawal__error" id="paga-withdraw-items-error"><?php echo esc_html( $errors['items'] ); ?></span>
					<?php endif; ?>
				</fieldset>
			<?php else : ?>
				<?php $pagapress_field( 'order', __( 'Order number', 'paga' ), 'text', 'off' ); ?>
			<?php endif; ?>
			<?php $pagapress_field( 'name', __( 'Your name', 'paga' ), 'text', 'name' ); ?>
			<?php $pagapress_field( 'email', $order ? __( 'Email address for the confirmation', 'paga' ) : __( 'Email address you ordered with', 'paga' ), 'email', 'email' ); ?>
			<p class="pagapress-withdrawal__field">
				<label for="paga-withdraw-note"><?php echo esc_html( $order ? __( 'Anything to add? (optional)', 'paga' ) : __( 'Only part of the order? Which items? (optional)', 'paga' ) ); ?></label>
				<textarea id="paga-withdraw-note" name="paga_note" rows="3" maxlength="1000"><?php echo esc_textarea( $values['note'] ); ?></textarea>
			</p>
			<p class="pagapress-withdrawal__trap" aria-hidden="true"><label for="paga-withdraw-url"><?php esc_html_e( 'Leave this field empty', 'paga' ); ?></label><input type="text" id="paga-withdraw-url" name="paga_url" value="" tabindex="-1" autocomplete="off" /></p>
			<input type="hidden" name="paga_ref" value="<?php echo esc_attr( $ref ); ?>" />
			<input type="hidden" name="paga_once" value="<?php echo esc_attr( $once ?? '' ); ?>" />
			<?php wp_nonce_field( $action, '_wpnonce', false ); ?>
			<p><button type="submit" class="button wp-element-button" name="<?php echo esc_attr( $action ); ?>" value="1"><?php echo esc_html( $confirm ); ?></button></p>
		</form>
	<?php endif; ?>
</div>
