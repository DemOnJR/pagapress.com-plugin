<?php
/**
 * Uninstall: removes data only when "Delete all data on uninstall" is enabled (Diagnostics module).
 *
 * @package PagaPress
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$pagapress_settings = get_option( 'pagapress_settings', array() );
if ( empty( $pagapress_settings['diagnostics']['delete_data'] ) ) {
	return;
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

$pagapress_posts = get_posts( array( 'post_type' => array( 'pagapress_bump', 'pagapress_upsell' ), 'posts_per_page' => -1, 'post_status' => 'any', 'fields' => 'ids' ) );
foreach ( $pagapress_posts as $pagapress_post_id ) {
	wp_delete_post( $pagapress_post_id, true );
}

// Transients (options named _transient_pagapress_* / _transient_timeout_pagapress_*).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own transients by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_pagapress_' ) . '%', $wpdb->esc_like( '_transient_timeout_pagapress_' ) . '%' ) );

// Meta the plugin stored on products, coupons and orders (_pagapress_*), and per-user meta (pagapress_*).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own post meta by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like( '_pagapress_' ) . '%' ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own user meta by prefix.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( 'pagapress_' ) . '%' ) );
$pagapress_orders_meta = $wpdb->prefix . 'wc_orders_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: check for the WooCommerce HPOS meta table.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pagapress_orders_meta ) ) ) === $pagapress_orders_meta ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: bulk-delete the plugin's own order meta (HPOS) by prefix.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $pagapress_orders_meta, $wpdb->esc_like( '_pagapress_' ) . '%' ) );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'pagapress' );
}
