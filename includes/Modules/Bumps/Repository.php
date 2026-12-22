<?php
/**
 * Storage for bumps: CPT `pagapress_bump` + post meta (config + counters).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class Repository {

	const POST_TYPE = 'pagapress_bump';

	/** Small autoloaded index of slots that have at least one active bump (avoids queries on every page). */
	const SLOT_INDEX_OPTION = 'pagapress_bumps_active_slots';

	/** Counter meta keys. */
	const META_VIEWS   = '_pagapress_views';
	const META_ACCEPTS = '_pagapress_accepts';
	const META_REMOVES = '_pagapress_removes';
	const META_ORDERS  = '_pagapress_orders';
	const META_REVENUE = '_pagapress_revenue';

	/** @var array|null Request cache of active bumps. */
	private static $active = null;

	public static function register_post_type(): void {
		if ( post_type_exists( self::POST_TYPE ) ) {
			return;
		}
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Order bumps', 'paga' ),
					'singular_name' => __( 'Order bump', 'paga' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'show_in_nav_menus'   => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'product',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Active (published) bumps with their config. Cached per request.
	 *
	 * @return array[] [ ['id'=>int,'title'=>string,'config'=>array], ... ]
	 */
	public static function active(): array {
		if ( null !== self::$active ) {
			return self::$active;
		}
		self::$active = array();
		if ( ! self::slots_index() ) {
			return self::$active;
		}
		$ids = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 200,
				'fields'                 => 'ids',
				'orderby'                => 'menu_order ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
			)
		);
		foreach ( $ids as $id ) {
			$config = BumpConfig::from_meta( get_post_meta( (int) $id, BumpConfig::META, true ) );
			if ( $config['active'] ) {
				self::$active[] = array(
					'id'     => (int) $id,
					'title'  => get_the_title( (int) $id ),
					'config' => $config,
				);
			}
		}
		return self::$active;
	}

	/** All bumps (admin list). */
	public static function all(): array {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 500,
				'orderby'        => 'menu_order ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$out[] = array(
				'id'     => (int) $post->ID,
				'title'  => $post->post_title,
				'config' => BumpConfig::from_meta( get_post_meta( $post->ID, BumpConfig::META, true ) ),
			);
		}
		return $out;
	}

	public static function get( int $id ): ?array {
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		return array(
			'id'     => (int) $post->ID,
			'title'  => $post->post_title,
			'config' => BumpConfig::from_meta( get_post_meta( $post->ID, BumpConfig::META, true ) ),
		);
	}

	public static function exists( int $id ): bool {
		return $id > 0 && self::POST_TYPE === get_post_type( $id );
	}

	/**
	 * Create or update.
	 *
	 * @param int    $id     0 = new.
	 * @param string $title  Internal name.
	 * @param array  $config Sanitized config.
	 * @return int Post id (0 on failure).
	 */
	public static function save( int $id, string $title, array $config ): int {
		$args = array(
			'post_type'   => self::POST_TYPE,
			'post_title'  => $title,
			'post_status' => $config['active'] ? 'publish' : 'draft',
			'menu_order'  => (int) $config['priority'],
		);
		if ( $id && self::exists( $id ) ) {
			$args['ID'] = $id;
			$result     = wp_update_post( $args, true );
		} else {
			$result = wp_insert_post( $args, true );
		}
		if ( is_wp_error( $result ) || ! $result ) {
			return 0;
		}
		update_post_meta( (int) $result, BumpConfig::META, $config );
		self::refresh_slots_index();
		return (int) $result;
	}

	public static function set_active( int $id, bool $active ): void {
		$bump = self::get( $id );
		if ( ! $bump ) {
			return;
		}
		$bump['config']['active'] = $active;
		self::save( $id, $bump['title'], $bump['config'] );
	}

	public static function delete( int $id ): void {
		if ( self::exists( $id ) ) {
			wp_delete_post( $id, true );
			self::refresh_slots_index();
		}
	}

	/** Slots that currently have at least one active bump. */
	public static function slots_index(): array {
		$index = get_option( self::SLOT_INDEX_OPTION, null );
		if ( ! is_array( $index ) ) {
			$index = self::refresh_slots_index();
		}
		return $index;
	}

	public static function refresh_slots_index(): array {
		self::$active = null;
		$slots        = array();
		$ids          = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			$config = BumpConfig::from_meta( get_post_meta( (int) $id, BumpConfig::META, true ) );
			if ( $config['active'] ) {
				$slots[ $config['slot'] ] = true;
			}
		}
		$slots = array_keys( $slots );
		update_option( self::SLOT_INDEX_OPTION, $slots, true );
		return $slots;
	}

	/**
	 * Counter changes between what an order added before and what it should add now (pure).
	 *
	 * @param array<int,float> $before bump id => revenue counted so far.
	 * @param array<int,float> $after  bump id => revenue it should count for.
	 * @return array<int,array{0:int,1:float}> bump id => [orders, revenue].
	 */
	public static function deltas( array $before, array $after ): array {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $id ) {
			$orders  = ( isset( $after[ $id ] ) ? 1 : 0 ) - ( isset( $before[ $id ] ) ? 1 : 0 );
			$revenue = round( (float) ( $after[ $id ] ?? 0 ) - (float) ( $before[ $id ] ?? 0 ), 4 );
			if ( $orders || abs( $revenue ) >= 0.00005 ) {
				$out[ (int) $id ] = array( $orders, $revenue );
			}
		}
		return $out;
	}

	public static function increment( int $id, string $key, float $by = 1.0 ): void {
		if ( ! self::exists( $id ) ) {
			return;
		}
		// One atomic UPDATE so two shoppers accepting at the same moment both count (read-then-write lost one).
		global $wpdb;
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter; post meta cache is cleared below.
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = ROUND(CAST(meta_value AS DECIMAL(20,6)) + %f, 6) WHERE post_id = %d AND meta_key = %s",
				$by,
				$id,
				$key
			)
		);
		if ( ! $updated && ! metadata_exists( 'post', $id, $key ) ) {
			add_post_meta( $id, $key, (string) round( $by, 6 ), true ) || self::increment_existing( $id, $key, $by );
		}
		wp_cache_delete( $id, 'post_meta' );
	}

	/** add_post_meta() lost a race to another first increment: add on top of it. */
	private static function increment_existing( int $id, string $key, float $by ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = ROUND(CAST(meta_value AS DECIMAL(20,6)) + %f, 6) WHERE post_id = %d AND meta_key = %s", $by, $id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter.
	}

	/**
	 * Stats per bump from post-meta counters, overridable by analytics via `pagapress_bumps_stats`.
	 *
	 * @param int[] $ids Bump ids.
	 * @return array id => [views, accepts, removes, orders, revenue, rate]
	 */
	public static function stats( array $ids ): array {
		$stats = array();
		foreach ( $ids as $id ) {
			$stats[ $id ] = array(
				'views'   => (int) get_post_meta( $id, self::META_VIEWS, true ),
				'accepts' => (int) get_post_meta( $id, self::META_ACCEPTS, true ),
				'removes' => (int) get_post_meta( $id, self::META_REMOVES, true ),
				'orders'  => (int) get_post_meta( $id, self::META_ORDERS, true ),
				'revenue' => (float) get_post_meta( $id, self::META_REVENUE, true ),
			);
		}
		/**
		 * Let the analytics module (or anyone) supply stats. Same shape; missing keys fall back to post meta.
		 *
		 * @param array $stats id => [views, accepts, removes, orders, revenue].
		 * @param int[] $ids
		 */
		$filtered = apply_filters( 'pagapress_bumps_stats', $stats, $ids );
		foreach ( $ids as $id ) {
			$row          = isset( $filtered[ $id ] ) && is_array( $filtered[ $id ] ) ? array_merge( $stats[ $id ], $filtered[ $id ] ) : $stats[ $id ];
			$row['rate']  = $row['views'] > 0 ? round( 100 * $row['accepts'] / $row['views'], 1 ) : 0.0;
			$stats[ $id ] = $row;
		}
		return $stats;
	}
}
