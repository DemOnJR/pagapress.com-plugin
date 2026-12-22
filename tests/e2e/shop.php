<?php
/**
 * What the browser test asks the shop, as JSON: `wp eval-file shop.php <command> [argument]`.
 *
 *   use <classic|block>    make that page the shop's checkout
 *   order <id>             the order as the shop stored it, and Paga's figures
 *   refund-bump <id>       refund the order bump's line
 *   cancel <id>            cancel the order
 *   log                    PHP errors that name Paga's files
 */

$command = $args[0] ?? '';
$ids     = get_option( 'paga_e2e' );
$order   = isset( $args[1] ) ? wc_get_order( (int) $args[1] ) : null;

if ( 'use' === $command ) {
	update_option( 'woocommerce_checkout_page_id', $ids[ $args[1] ] );
	echo wp_json_encode( array( 'url' => get_permalink( $ids[ $args[1] ] ) ) );
	return;
}
if ( 'log' === $command ) {
	$file  = WP_CONTENT_DIR . '/debug.log';
	$lines = is_readable( $file ) ? file( $file, FILE_IGNORE_NEW_LINES ) : array();
	echo wp_json_encode( array_values( preg_grep( '#PHP (Fatal|Parse|Warning|Notice|Deprecated).*plugins/paga/#', $lines ) ) );
	return;
}
if ( ! $order ) {
	WP_CLI::error( 'No such order' );
}
if ( 'refund-bump' === $command ) {
	foreach ( $order->get_items() as $item_id => $item ) {
		if ( $item->get_meta( '_pagapress_bump_id' ) ) {
			$tax    = array_map( 'floatval', $item->get_taxes()['total'] );
			$refund = wc_create_refund(
				array(
					'order_id'   => $order->get_id(),
					'amount'     => wc_format_decimal( $item->get_total() + array_sum( $tax ), 2 ),
					'line_items' => array(
						$item_id => array(
							'qty'          => $item->get_quantity(),
							'refund_total' => $item->get_total(),
							'refund_tax'   => $tax,
						),
					),
				)
			);
			if ( is_wp_error( $refund ) ) {
				WP_CLI::error( $refund->get_error_message() );
			}
		}
	}
}
if ( 'cancel' === $command ) {
	$order->update_status( 'cancelled' );
}

global $wpdb;
$order = wc_get_order( $order->get_id() );
$items = array();
foreach ( $order->get_items() as $item ) {
	$items[ $item->get_name() ] = array(
		'qty'   => $item->get_quantity(),
		'total' => round( (float) $item->get_total(), 2 ),
		'bump'  => (int) $item->get_meta( '_pagapress_bump_id' ),
	);
}
$bump  = \PagaPress\Modules\Bumps\Repository::stats( array( $ids['bump'] ) );
$promo = \PagaPress\Modules\Promotions\Repository::stats();
echo wp_json_encode(
	array(
		'status'     => $order->get_status(),
		'total'      => round( (float) $order->get_total(), 2 ),
		'tax'        => round( (float) $order->get_total_tax(), 2 ),
		'method'     => $order->get_payment_method(),
		'email'      => $order->get_billing_email(),
		'refunded'   => round( (float) $order->get_total_refunded(), 2 ),
		'items'      => $items,
		'bump_id'    => $ids['bump'],
		'rule_id'    => $ids['rule'],
		'bump_stats' => $bump,
		'promo'      => $promo,
		'events'     => $wpdb->get_results( $wpdb->prepare( 'SELECT event, object_id, value FROM %i WHERE order_id = %d ORDER BY id', $wpdb->prefix . 'pagapress_events', $order->get_id() ), ARRAY_A ),
	)
);
