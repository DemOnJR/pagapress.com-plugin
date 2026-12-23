<?php
/**
 * Background jobs of tools that are switched off.
 *
 * A job whose tool is off would only fail (nothing answers it), so it is taken off the schedule. The nightly clean-up is
 * different: what a tool stored about shoppers must still be deleted in time, so it goes on until nothing is left.
 *
 * @package PagaPress
 */

namespace PagaPress;

use PagaPress\Modules\Affiliates\Ledger;
use PagaPress\Modules\Analytics\Module as Analytics;
use PagaPress\Modules\Delivery\Reminders;
use PagaPress\Modules\Recovery\Dispatcher;
use PagaPress\Modules\Upsells\LinkedOrder;

defined( 'ABSPATH' ) || exit;

final class Jobs {

	const GROUP = 'pagapress';
	const SEEN  = 'pagapress_jobs_checked';

	/** Module => its repeated jobs, and the "looked at" note that would keep them from coming back at once. */
	const REPEATED = array(
		'recovery'   => array( array( Dispatcher::HOOK ), 'pagapress_rc_sched_ok' ),
		'affiliates' => array( array( Ledger::APPROVE_HOOK ), 'pagapress_aff_sched_ok' ),
		'delivery'   => array( array( Reminders::HOOK ), 'pagapress_delivery_reminders_checked' ),
		'analytics'  => array( array(), 'pagapress_analytics_purge_checked' ),
	);

	/** Module => its nightly clean-up and the table it empties (without prefix). */
	const CLEANUP = array(
		'recovery'   => array( Dispatcher::DAILY, 'pagapress_carts' ),
		'affiliates' => array( Ledger::DAILY_HOOK, 'pagapress_aff_visits' ),
		'analytics'  => array( Analytics::PURGE_HOOK, 'pagapress_events' ),
	);

	public static function init(): void {
		foreach ( self::CLEANUP as $module => $job ) {
			if ( ! Settings::module_enabled( $module ) ) {
				add_action(
					$job[0],
					static function () use ( $module ) {
						self::clean_up( $module );
					}
				);
			}
		}
		if ( ! Settings::module_enabled( 'upsells' ) ) {
			// Orders of accepted offers that still wait for payment.
			add_action( LinkedOrder::CANCEL_HOOK, array( LinkedOrder::class, 'cancel_unpaid' ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'tidy' ) );
		add_action( 'action_scheduler_run_queue', array( __CLASS__, 'tidy' ), 4 );
	}

	/** @return string[] Tools with jobs that are off. */
	private static function off(): array {
		return array_values(
			array_filter(
				array_keys( self::REPEATED ),
				static function ( $module ) {
					return ! Settings::module_enabled( $module );
				}
			)
		);
	}

	/** Look once a day, and right after a tool was switched on or off. */
	public static function tidy(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$off  = self::off();
		$seen = PAGAPRESS_VERSION . '|' . implode( ',', $off );
		if ( get_transient( self::SEEN ) === $seen ) {
			return;
		}
		set_transient( self::SEEN, $seen, DAY_IN_SECONDS );
		foreach ( $off as $module ) {
			list( $hooks, $flag ) = self::REPEATED[ $module ];
			foreach ( $hooks as $hook ) {
				if ( as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
					as_unschedule_all_actions( $hook, array(), self::GROUP );
				}
			}
			delete_transient( $flag );
			if ( ! isset( self::CLEANUP[ $module ] ) ) {
				continue;
			}
			list( $hook, $table ) = self::CLEANUP[ $module ];
			$planned              = as_has_scheduled_action( $hook, array(), self::GROUP );
			$needed               = self::has_rows( $table );
			if ( $needed && ! $planned ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $hook, array(), self::GROUP, true );
			} elseif ( ! $needed && $planned ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
		}
	}

	private static function clean_up( string $module ): void {
		$tool = Plugin::instance()->module( $module );
		if ( $tool && method_exists( $tool, 'clean_up' ) ) {
			$tool->clean_up();
		}
	}

	private static function has_rows( string $table ): bool {
		global $wpdb;
		$name = $wpdb->prefix . $table;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables, at most once a day.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) {
			return false;
		}
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $name ) );
		// phpcs:enable
	}
}
