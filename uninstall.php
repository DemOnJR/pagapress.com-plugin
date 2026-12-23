<?php
/**
 * Uninstall: removes data only when "Also erase everything when the plugin is deleted" is on (Diagnostics settings).
 *
 * @package PagaPress
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$pagapress_settings = get_option( 'pagapress_settings', array() );
if ( empty( $pagapress_settings['diagnostics']['delete_data'] ) ) {
	return;
}

// The page Paga made for withdrawals, unless something else was written on it.
$pagapress_page = get_post( (int) get_option( 'pagapress_withdrawal_page' ) );
if ( $pagapress_page && '[pagapress_withdrawal]' === trim( preg_replace( '/<!--.*?-->/s', '', $pagapress_page->post_content ) ) ) {
	wp_trash_post( $pagapress_page->ID );
}

global $wpdb;
// Table names follow the module convention {prefix}pagapress_*.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: list the plugin's own tables to drop.
$pagapress_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'pagapress_' ) . '%' ) );
foreach ( $pagapress_tables as $pagapress_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall: drop the plugin's own tables (opt-in "delete all data").
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $pagapress_table ) );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own options by prefix (no core API for a LIKE delete).
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'pagapress_' ) . '%' ) );

// Every status by name: 'any' leaves out what is in the trash.
$pagapress_posts = get_posts( array( 'post_type' => array( 'pagapress_bump', 'pagapress_upsell' ), 'posts_per_page' => -1, 'post_status' => array_values( get_post_stati() ), 'fields' => 'ids' ) );
foreach ( $pagapress_posts as $pagapress_post_id ) {
	wp_delete_post( $pagapress_post_id, true );
}

// Short-lived locks are options that start with an underscore.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own options by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_pagapress_' ) . '%' ) );

// Transients (options named _transient_pagapress_* / _transient_timeout_pagapress_*).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own transients by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_pagapress_' ) . '%', $wpdb->esc_like( '_transient_timeout_pagapress_' ) . '%' ) );

// Meta the plugin stored on products, coupons, orders and order lines (_pagapress_*), on categories (pagapress_*)
// and on users (pagapress_* and _pagapress_*).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own post meta by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like( '_pagapress_' ) . '%' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own term meta by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->termmeta, $wpdb->esc_like( 'pagapress_' ) . '%' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own user meta by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( 'pagapress_' ) . '%', $wpdb->esc_like( '_pagapress_' ) . '%' ) );

// Preparation days on products and delivery details on orders use the shorter _paga_ prefix.
// Named one by one: other plugins may use that prefix too.
$pagapress_paga_keys = array( '_paga_prep_days', '_paga_delivery_date', '_paga_delivery_time', '_paga_delivery_type', '_paga_delivery_location' );
foreach ( $pagapress_paga_keys as $pagapress_key ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own post meta by key.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->postmeta, $pagapress_key ) );
}

$pagapress_orders_meta = $wpdb->prefix . 'wc_orders_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: check for the WooCommerce HPOS meta table.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pagapress_orders_meta ) ) ) === $pagapress_orders_meta ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own order meta (HPOS) by prefix.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $pagapress_orders_meta, $wpdb->esc_like( '_pagapress_' ) . '%' ) );
	foreach ( $pagapress_paga_keys as $pagapress_key ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own order meta (HPOS) by key.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $pagapress_orders_meta, $pagapress_key ) );
	}
}

$pagapress_item_meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: check for the WooCommerce order line meta table.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pagapress_item_meta ) ) ) === $pagapress_item_meta ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own order line meta by prefix.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $pagapress_item_meta, $wpdb->esc_like( '_pagapress_' ) . '%' ) );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'pagapress' );
}
// The one job that uses WP-Cron when Action Scheduler cannot take it.
wp_unschedule_hook( 'pagapress_guard_alert' );
