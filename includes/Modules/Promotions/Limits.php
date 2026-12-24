<?php
/**
 * "Only for the first 100 orders", "once per customer": how often a promotion may be used.
 *
 * Every order placed with a limited promotion takes a place, one row per order and promotion in
 * `{prefix}pagapress_promo_places`. Unlike the figures in the list (paid orders only), an order that still waits for its
 * payment has a place too, otherwise a bank transfer would let everybody in. A cancelled or failed order gives it back.
 *
 * The customer is known by the account or by the email address, which is kept as a keyed hash.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Limits {

	/** Orders with these statuses have no place. */
	const FREE = array( 'cancelled', 'failed', 'trash', 'checkout-draft', 'auto-draft' );

	/** @var array<string,array{all:int,mine:int}> Answers in this request. */
	private static $memo = array();

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pagapress_promo_places';
	}

	public static function schema( string $prefix, string $collate ): string {
		return "CREATE TABLE {$prefix}pagapress_promo_places (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				rule_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				person varchar(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY order_rule (order_id,rule_id),
				KEY rule_user (rule_id,user_id),
				KEY rule_person (rule_id,person)
			) {$collate};";
	}

	/** Can this promotion be used only so many times? */
	public static function has( array $rule ): bool {
		return ! empty( $rule['limits']['total'] ) || ! empty( $rule['limits']['customer'] );
	}

	/**
	 * What keeps a promotion from this cart (pure).
	 *
	 * @param array                   $rule Normalized rule.
	 * @param array{all:int,mine:int} $used Orders that have a place: everybody's and this customer's.
	 * @return string '' or a reason: limit_total | limit_customer.
	 */
	public static function reason( array $rule, array $used ): string {
		$total = (int) ( $rule['limits']['total'] ?? 0 );
		$each  = (int) ( $rule['limits']['customer'] ?? 0 );
		if ( $each && $used['mine'] >= $each ) {
			return 'limit_customer';
		}
		return $total && $used['all'] >= $total ? 'limit_total' : '';
	}

	/** Have all its orders been placed? */
	public static function used_up( array $rule ): bool {
		return ! empty( $rule['limits']['total'] ) && 'limit_total' === self::reason( array( 'limits' => array( 'total' => $rule['limits']['total'] ) ), self::used( (int) $rule['id'] ) );
	}

	/** The email address as it is stored: enough to recognise it, not to read it. */
	public static function person( string $email ): string {
		$email = strtolower( trim( $email ) );
		return '' === $email ? '' : hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
	}

	/**
	 * Orders that have a place.
	 *
	 * @param int[] $without Orders that do not count: the one this shopper is about to pay again.
	 * @return array{all:int,mine:int}
	 */
	public static function used( int $rule_id, int $user_id = 0, string $email = '', array $without = array() ): array {
		$person = self::person( $email );
		$key    = $rule_id . '|' . $user_id . '|' . $person . '|' . implode( ',', $without );
		if ( ! isset( self::$memo[ $key ] ) ) {
			global $wpdb;
			$one   = (int) ( $without[0] ?? 0 );
			$other = (int) ( $without[1] ?? 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_places; must be up to date, remembered for this request.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS everybody, COALESCE(SUM( ( user_id > 0 AND user_id = %d ) OR ( person <> '' AND person = %s ) ),0) AS mine FROM %i WHERE rule_id = %d AND order_id NOT IN (%d, %d)",
					$user_id,
					$person,
					self::table(),
					$rule_id,
					$one,
					$other
				),
				ARRAY_A
			);
			self::$memo[ $key ] = array(
				'all'  => (int) ( $row['everybody'] ?? 0 ),
				'mine' => (int) ( $row['mine'] ?? 0 ),
			);
		}
		return self::$memo[ $key ];
	}

	/**
	 * Orders this shopper started and has not paid: paying again must not cost the discount.
	 *
	 * @return int[] Two at most.
	 */
	public static function own_open_orders(): array {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		$out     = array();
		foreach ( $session ? array( 'order_awaiting_payment', 'store_api_draft_order' ) : array() as $key ) {
			$order = wc_get_order( absint( $session->get( $key ) ) );
			if ( $order instanceof \WC_Order && $order->has_status( array( 'pending', 'failed', 'checkout-draft' ) ) ) {
				$out[] = $order->get_id();
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Give an order its places, or take them back. Safe to repeat.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function sync( $order ): void {
		$meta = $order->get_meta( Orders::META );
		if ( ! is_array( $meta ) || empty( $meta['rules'] ) || ! $order->get_meta( Orders::TRACKED ) ) {
			return;
		}
		if ( $order->has_status( self::FREE ) ) {
			self::forget( array( 'order_id' => $order->get_id() ) );
			return;
		}
		$rules = Repository::all();
		foreach ( array_keys( (array) $meta['rules'] ) as $id ) {
			if ( ! isset( $rules[ (int) $id ] ) || ! self::has( $rules[ (int) $id ] ) || (int) $order->get_meta( Orders::TRACKED ) < $rules[ (int) $id ]['limits']['since'] ) {
				continue; // Also an order from before the limit, when its status changes now.
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table pagapress_promo_places; UNIQUE order_id + rule_id makes it safe to repeat.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (rule_id, order_id, user_id, person) VALUES (%d, %d, %d, %s)', self::table(), (int) $id, $order->get_id(), (int) $order->get_customer_id(), self::person( (string) $order->get_billing_email() ) ) );
		}
		self::$memo = array();
	}

	/** Remove places: of one order or of one promotion. */
	public static function forget( array $where ): void {
		global $wpdb;
		$wpdb->delete( self::table(), $where, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$memo = array();
	}

	/** The customer's data is erased from the order: its place stays, but no longer says whose it was. */
	public static function anonymize( $order ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'user_id' => 0, 'person' => '' ), array( 'order_id' => $order->get_id() ), array( '%d', '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$memo = array();
	}

	/** @param int $order_id Deleted order. */
	public static function on_delete( $order_id ): void {
		self::forget( array( 'order_id' => absint( $order_id ) ) );
	}
}
