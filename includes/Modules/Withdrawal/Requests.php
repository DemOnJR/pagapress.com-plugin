<?php
/**
 * The withdrawals that came in (table pagapress_withdrawals).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

defined( 'ABSPATH' ) || exit;

final class Requests {

	const PER_PAGE = 50;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_withdrawals';
	}

	public static function schema( string $prefix, string $collate ): string {
		return "CREATE TABLE {$prefix}pagapress_withdrawals (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				unique_key char(40) NOT NULL,
				created datetime NOT NULL,
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				order_text varchar(100) NOT NULL DEFAULT '',
				name varchar(200) NOT NULL DEFAULT '',
				email varchar(200) NOT NULL DEFAULT '',
				items longtext NULL,
				note text NULL,
				status varchar(20) NOT NULL DEFAULT 'new',
				mailed tinyint(1) NOT NULL DEFAULT 0,
				locale varchar(20) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY unique_key (unique_key),
				KEY order_id (order_id),
				KEY status (status),
				KEY email (email(100))
			) {$collate};";
	}

	/** @param array|null $row Row of the table. */
	private static function read( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$items        = json_decode( (string) $row['items'], true );
		$row['id']    = (int) $row['id'];
		$row['items'] = array(); // Order line id => "2 × Name".
		$row['qty']   = array(); // Order line id => 2.0; null = all of it (before 1.8.1).
		foreach ( is_array( $items ) ? $items : array() as $line => $item ) {
			$row['items'][ $line ] = (string) ( is_array( $item ) ? ( $item[0] ?? '' ) : $item );
			$row['qty'][ $line ]   = is_array( $item ) ? (float) ( $item[1] ?? 0 ) : null;
		}
		$row['time']  = (int) strtotime( $row['created'] . ' UTC' );
		$row['note']  = (string) $row['note'];
		return $row;
	}

	/**
	 * Store a withdrawal; the same one sent again returns the first.
	 *
	 * @param array $r key, order_id, order_text, name, email, items (line id => [ text, quantity ]), note.
	 * @return array|null Row with 'fresh' => bool; null when the database refused it.
	 */
	public static function add( array $r ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; the unique key makes a double click one withdrawal.
		$new = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (unique_key, created, order_id, order_text, name, email, items, note, locale) VALUES (%s, %s, %d, %s, %s, %s, %s, %s, %s)', self::table(), $r['key'], gmdate( 'Y-m-d H:i:s' ), (int) $r['order_id'], $r['order_text'], $r['name'], $r['email'], (string) wp_json_encode( $r['items'], JSON_UNESCAPED_UNICODE ), $r['note'], determine_locale() ) );
		$row = self::by_key( $r['key'] );
		if ( $row ) {
			$row['fresh'] = 1 === (int) $new;
		}
		return $row;
	}

	/** What the same form already stored. */
	public static function by_key( string $key ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return self::read( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE unique_key = %s', self::table(), $key ), ARRAY_A ) );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return self::read( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ) );
	}

	/** @return array[] Oldest first. */
	public static function of_order( int $order_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return array_map( array( __CLASS__, 'read' ), $order_id ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', self::table(), $order_id ), ARRAY_A ) : array() );
	}

	/** @return array[] Of one person, oldest first. */
	public static function of_email( string $email, int $page, int $limit = 100 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return array_map( array( __CLASS__, 'read' ), '' === $email ? array() : (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id LIMIT %d OFFSET %d', self::table(), $email, $limit, ( max( 1, $page ) - 1 ) * $limit ), ARRAY_A ) );
	}

	/** How many this address sent in the last day. */
	public static function recent( string $email ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s AND created > %s', self::table(), $email, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	/** Those to deal with first, then the newest. */
	public static function page( int $page ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return array_map( array( __CLASS__, 'read' ), (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY status = 'new' DESC, id DESC LIMIT %d OFFSET %d", self::table(), self::PER_PAGE, ( max( 1, $page ) - 1 ) * self::PER_PAGE ), ARRAY_A ) );
	}

	public static function count( string $status = '' ): int {
		global $wpdb;
		if ( '' === $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::table(), $status ) );
	}

	/** @param array $values status, mailed. */
	public static function update( int $id, array $values ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( self::table(), $values, array( 'id' => $id ) );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( self::table(), array( 'id' => $id ) );
	}
}
