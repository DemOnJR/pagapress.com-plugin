<?php
/**
 * One rule for every statistic that comes from an order: does the order count, and for how much?
 *
 * - An order counts once it is paid: a paid status (processing, completed), or any other status after a payment date
 *   was set (custom statuses, on hold after payment). Waiting for payment, failed, cancelled, fully refunded, draft and
 *   trashed orders do not count.
 * - Its value is the order total minus refunds. What an offer brought in (order bumps, after-purchase offers) is the
 *   price of its products without tax and shipping, minus refunds.
 *
 * Whenever that answer may have changed, `pagapress_order_stats` runs and each tool brings its own figures in line
 * (see `boot_stats()` in the modules). Listeners set absolute values, so running it again changes nothing.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class OrderStats {

	const REBUILD_HOOK   = 'pagapress_stats_rebuild';
	const REBUILD_OPTION = 'pagapress_stats_rebuild_cursor';
	const REBUILD_BATCH  = 50;

	/** Never count, whatever their payment date says. */
	const EXCLUDED = array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft', 'draft', 'auto-draft', 'trash' );

	// ---- Pure rules --------------------------------------------------------------------------------------------

	/**
	 * @param string   $status        Order status without the wc- prefix.
	 * @param string[] $paid_statuses Statuses the shop treats as paid.
	 * @param bool     $has_paid_date The order has a payment date.
	 */
	public static function counts( string $status, array $paid_statuses, bool $has_paid_date ): bool {
		if ( in_array( $status, self::EXCLUDED, true ) ) {
			return false;
		}
		return in_array( $status, $paid_statuses, true ) || $has_paid_date;
	}

	public static function net( float $total, float $refunded ): float {
		return max( 0.0, round( $total - $refunded, 4 ) );
	}

	/**
	 * Revenue per bump after refunds.
	 *
	 * @param array $lines Rows of [bump_id, line total, refunded amount of that line].
	 * @param float $net   Order value after refunds: bumps can never have brought in more than that.
	 * @return array<int,float> bump id => revenue. Bumps that were refunded completely are left out.
	 */
	public static function bump_totals( array $lines, float $net ): array {
		$out = array();
		foreach ( $lines as $line ) {
			list( $id, $total, $refunded ) = $line;
			$left = self::net( (float) $total, (float) $refunded );
			if ( $id <= 0 || ( $refunded > 0 && $left <= 0 ) ) {
				continue;
			}
			$out[ (int) $id ] = ( $out[ (int) $id ] ?? 0.0 ) + $left;
		}
		$sum = array_sum( $out );
		if ( $sum > $net ) {
			foreach ( $out as $id => $value ) {
				$out[ $id ] = round( $value * $net / $sum, 4 );
			}
		}
		return $out;
	}

	// ---- Orders ------------------------------------------------------------------------------------------------

	public static function order_counts( \WC_Order $order ): bool {
		$counts = self::counts( (string) $order->get_status(), wc_get_is_paid_statuses(), (bool) $order->get_date_paid() );
		/**
		 * Whether an order counts in the statistics.
		 *
		 * @param bool      $counts Counts.
		 * @param \WC_Order $order  Order.
		 */
		return (bool) apply_filters( 'pagapress_order_counts', $counts, $order );
	}

	public static function order_net( \WC_Order $order ): float {
		return self::net( (float) $order->get_total(), (float) $order->get_total_refunded() );
	}

	/** What the products of an order brought in: excluding tax and shipping, after refunds. For after-purchase offers. */
	public static function offer_net( \WC_Order $order ): float {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$lines[] = array( 1, (float) $item->get_total(), (float) $order->get_total_refunded_for_item( (int) $item_id ) );
		}
		return self::bump_totals( $lines, self::order_net( $order ) )[1] ?? 0.0;
	}

	/** @return array<int,float> bump id => revenue excluding tax, after refunds. */
	public static function order_bumps( \WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$bump_id = (int) $item->get_meta( '_pagapress_bump_id' );
			if ( $bump_id > 0 ) {
				$lines[] = array( $bump_id, (float) $item->get_total(), (float) $order->get_total_refunded_for_item( (int) $item_id ) );
			}
		}
		return $lines ? self::bump_totals( $lines, self::order_net( $order ) ) : array();
	}

	// ---- Hooks -------------------------------------------------------------------------------------------------

	public static function init(): void {
		foreach ( array( 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_order_status_changed', 'woocommerce_payment_complete', 'woocommerce_order_refunded', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'trashed_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'refresh' ), 100, 1 );
		}
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'on_refund_deleted' ), 100, 2 );
		add_action( self::REBUILD_HOOK, array( __CLASS__, 'rebuild' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_rebuild' ) );
		add_action( 'action_scheduler_run_queue', array( __CLASS__, 'ensure_rebuild' ), 5 );
	}

	public static function on_refund_deleted( $refund_id, $order_id ): void {
		self::refresh( $order_id );
	}

	/** @param int|\WC_Order $order Order or id. Other post types are ignored. */
	public static function refresh( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			if ( doing_action( 'trashed_post' ) || doing_action( 'untrashed_post' ) ) {
				if ( 'shop_order' !== get_post_type( (int) $order ) ) {
					return;
				}
			}
			$order = wc_get_order( absint( $order ) );
		}
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		try {
			/**
			 * An order may count differently now: bring statistics in line. Must be safe to run repeatedly.
			 *
			 * @param \WC_Order $order  Order.
			 * @param bool      $counts Whether it counts.
			 * @param float     $net    Order total minus refunds.
			 */
			do_action( 'pagapress_order_stats', $order, self::order_counts( $order ), self::order_net( $order ) );
		} catch ( \Throwable $e ) {
			// Statistics must never break a payment.
			wc_get_logger()->error( 'Order statistics failed for order ' . $order->get_id() . ': ' . $e->getMessage(), array( 'source' => 'pagapress' ) );
		}
	}

	// ---- One-time correction of figures recorded before 1.4.2 --------------------------------------------------

	/** Ask for a rebuild; it starts with the next admin visit or background run. */
	public static function request_rebuild(): void {
		update_option( self::REBUILD_OPTION, 0, true );
	}

	public static function ensure_rebuild(): void {
		if ( false === get_option( self::REBUILD_OPTION ) || ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::REBUILD_HOOK, array(), 'pagapress' ) ) {
			as_enqueue_async_action( self::REBUILD_HOOK, array(), 'pagapress' );
		}
	}

	/** One batch, in order id order; the cursor lets it continue after an interruption. */
	public static function rebuild(): void {
		$cursor = get_option( self::REBUILD_OPTION );
		if ( false === $cursor ) {
			return;
		}
		$ids = self::recorded_order_ids( (int) $cursor, self::REBUILD_BATCH );
		foreach ( $ids as $id ) {
			self::refresh( $id );
			update_option( self::REBUILD_OPTION, $id, true );
		}
		if ( count( $ids ) < self::REBUILD_BATCH ) {
			delete_option( self::REBUILD_OPTION );
			return;
		}
		as_enqueue_async_action( self::REBUILD_HOOK, array(), 'pagapress' );
	}

	/** Orders that any statistic refers to. @return int[] */
	private static function recorded_order_ids( int $after, int $limit ): array {
		global $wpdb;
		$p       = $wpdb->prefix . 'pagapress_';
		$sources = array(
			array( $p . 'events', 'order_id', '' ),
			array( $p . 'carts', 'order_id', '' ),
			array( $p . 'promo_usage', 'order_id', '' ),
			array( $wpdb->postmeta, 'post_id', '_pagapress_bumps' ),
			array( $wpdb->prefix . 'wc_orders_meta', 'order_id', '_pagapress_bumps' ),
		);
		$ids = array();
		foreach ( $sources as $s ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time background job over the plugin's own rows.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $s[0] ) ) ) !== $s[0] ) {
				continue;
			}
			$found = '' === $s[2]
				? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE %i > %d ORDER BY 1 LIMIT %d', $s[1], $s[0], $s[1], $after, $limit ) )
				: $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND %i > %d ORDER BY 1 LIMIT %d', $s[1], $s[0], $s[2], $s[1], $after, $limit ) );
			// phpcs:enable
			$ids = array_merge( $ids, array_map( 'intval', (array) $found ) );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}
}
