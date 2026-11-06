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

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'pagapress' );
}
