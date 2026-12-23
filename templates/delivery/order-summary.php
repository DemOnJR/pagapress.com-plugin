<?php
/**
 * Delivery / pickup details of an order (thank-you, My Account, HTML emails, admin order screen).
 *
 * Override: yourtheme/pagapress/delivery/order-summary.php
 *
 * @var array     $rows    [ [label, value], ... ] (plain text; values may contain line breaks).
 * @var \WC_Order $order   Order.
 * @var string    $context 'details' | 'email' | 'admin'.
 * @var string    $heading Section heading.
 * @var string    $change  'details': the form to change the date; 'email': the link to it; '' or not set when it cannot be changed.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;
/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template scope: included inside PagaPress\Templates::render(), not global. */

if ( 'admin' === $context ) : ?>
	<div class="pagapress-delivery-admin">
		<h3><?php echo esc_html( $heading ); ?></h3>
		<p>
			<?php foreach ( $rows as $row ) : ?>
				<strong><?php echo esc_html( $row[0] ); ?>:</strong> <?php echo nl2br( esc_html( $row[1] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><br />
			<?php endforeach; ?>
		</p>
	</div>
<?php elseif ( 'email' === $context ) : ?>
	<div style="margin-bottom: 24px;">
		<h2><?php echo esc_html( $heading ); ?></h2>
		<table cellspacing="0" cellpadding="6" border="1" style="width: 100%; border-collapse: collapse;">
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<th scope="row" style="text-align: left;"><?php echo esc_html( $row[0] ); ?></th>
						<td style="text-align: left;"><?php echo nl2br( esc_html( $row[1] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $change ) ) : ?>
			<p><a href="<?php echo esc_url( $change ); ?>"><?php esc_html_e( 'Change the date', 'paga' ); ?></a></p>
		<?php endif; ?>
	</div>
<?php else : ?>
	<section class="woocommerce-delivery-details pagapress-delivery-details" id="paga-delivery">
		<h2 class="woocommerce-column__title"><?php echo esc_html( $heading ); ?></h2>
		<table class="woocommerce-table shop_table pagapress-delivery-details__table">
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row[0] ); ?></th>
						<td><?php echo nl2br( esc_html( $row[1] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php echo $change ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in delivery/change-date.php. ?>
	</section>
<?php
endif;
