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
	const DB_VERSION        = '1.4.0';
	const SCHEDULE_FLAGS    = array( 'pagapress_rc_sched_ok', 'pagapress_aff_sched_ok', 'pagapress_analytics_purge_checked', 'pagapress_delivery_reminders_checked', Jobs::SEEN );

	public static function activate(): void {
		self::keep_address_on_existing_stores();
		self::maybe_upgrade();
		self::create_tables();
		do_action( 'pagapress_activated' );
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'pagapress' );
		}
		// The modules remember (with the version that checked) that their jobs exist: forget it, so they are created
		// again right after the plugin is switched back on.
		foreach ( self::SCHEDULE_FLAGS as $flag ) {
			delete_transient( $flag );
		}
		do_action( 'pagapress_deactivated' );
	}

	public static function maybe_upgrade(): void {
		self::keep_address_on_existing_stores();
		$installed = get_option( self::DB_VERSION_OPTION );
		if ( $installed !== self::DB_VERSION ) {
			self::create_tables();
			if ( false !== $installed && version_compare( (string) $installed, '1.4.0', '<' ) ) {
				// Before 1.2.0 figures included unpaid, failed and refunded orders; before 1.4.0 after-purchase offers included tax.
				OrderStats::request_rebuild();
			}
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}
	}

	/**
	 * Since 1.4.0 address autocomplete (which contacts Photon or Google) is off until the store owner switches it on.
	 * Stores that installed an earlier version had it on by default: keep it on for them, once.
	 */
	private static function keep_address_on_existing_stores(): void {
		if ( false !== get_option( 'pagapress_address_default_checked' ) ) {
			return;
		}
		$settings = get_option( 'pagapress_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( false !== get_option( self::DB_VERSION_OPTION ) && ! isset( $settings['modules']['address'] ) ) {
			$settings['modules']            = isset( $settings['modules'] ) && is_array( $settings['modules'] ) ? $settings['modules'] : array();
			$settings['modules']['address'] = true;
			update_option( 'pagapress_settings', $settings, false );
		}
		add_option( 'pagapress_address_default_checked', '1', '', false );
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
