<?php
/**
 * Echo of the customer's order note.
 *
 * Override: yourtheme/pagapress/upsells/customer-note.php
 *
 * @var string    $note
 * @var \WC_Order $order
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="pagapress-ty pagapress-customer-note" aria-labelledby="pagapress-note-title">
	<h2 class="pagapress-ty__title" id="pagapress-note-title"><?php esc_html_e( 'Your note', 'pagapress' ); ?></h2>
	<blockquote class="pagapress-customer-note__text"><?php echo nl2br( esc_html( $note ) ); ?></blockquote>
</section>
