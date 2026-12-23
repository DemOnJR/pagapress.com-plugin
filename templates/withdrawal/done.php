<?php
/**
 * After a withdrawal was sent: what was received, and when.
 *
 * Override: yourtheme/pagapress/withdrawal/done.php
 *
 * @var array[] $rows   [ [ label, text ], … ].
 * @var string  $email  Where the confirmation went.
 * @var bool    $mailed Whether it could be sent.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */
?>
<div class="pagapress-withdrawal">
	<div class="pagapress-withdrawal__message is-status" role="status">
		<p><strong><?php esc_html_e( 'We received your withdrawal.', 'paga' ); ?></strong></p>
		<?php if ( $mailed ) : ?>
			<?php /* translators: %s: email address */ ?>
			<p><?php echo esc_html( sprintf( __( 'A confirmation is on its way to %s.', 'paga' ), $email ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'The confirmation email could not be sent just now. Please print or save this page.', 'paga' ); ?></p>
		<?php endif; ?>
	</div>
	<dl class="pagapress-withdrawal__rows">
		<?php foreach ( $rows as $row ) : ?>
			<div><dt><?php echo esc_html( $row[0] ); ?></dt><dd><?php echo nl2br( esc_html( $row[1] ) ); ?></dd></div>
		<?php endforeach; ?>
	</dl>
</div>
