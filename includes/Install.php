<?php
/**
 * Installation, DB schema and upgrades.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Install {

	const DB_VERSION_OPTION = 'pagapress_db_version';
	const DB_VERSION        = '1.1.0';

	public static function activate(): void {
		self::create_tables();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		do_action( 'pagapress_activated' );
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'pagapress' );
		}
		do_action( 'pagapress_deactivated' );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();
		foreach ( Plugin::instance()->modules() as $module ) {
			foreach ( $module->tables( $wpdb->prefix, $collate ) as $sql ) {
				dbDelta( $sql );
			}
		}
	}

	/** Table names created by modules, for uninstall. */
	public static function table_names(): array {
		global $wpdb;
		$names = array();
		foreach ( Plugin::instance()->modules() as $module ) {
			foreach ( $module->tables( $wpdb->prefix, '' ) as $sql ) {
				if ( preg_match( '/CREATE TABLE\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) {
					$names[] = $m[1];
				}
			}
		}
		return $names;
	}
}
