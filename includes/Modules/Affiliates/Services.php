<?php
/**
 * Service container + shared helpers for the affiliates module.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Services {

	const SECRET_OPTION = 'pagapress_aff_secret';
	const COUPON_META   = '_pagapress_affiliate_id';
	const AUTO_META     = '_pagapress_affiliate_auto_apply';
	const ORDER_META    = '_pagapress_affiliate';
	const REASON_META   = '_pagapress_affiliate_reason';
	/** User meta: ['text' => how to pay them, 'changed' => when, UTC timestamp]. Never in emails, logs or CSVs. */
	const DETAILS_META  = 'pagapress_aff_payment';
	const GROUP         = 'pagapress';

	/** @var Module */
	public $module;

	/** @var array */
	private $instances = array();

	/** @var bool */
	private $booted = false;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		$this->tracking()->hooks();
		$this->attribution()->hooks();
		$this->ledger()->hooks();
		$this->portal()->hooks();
		add_action( 'pagapress_settings_saved_' . Module::ID, array( $this, 'on_settings_saved' ) );
		do_action( 'pagapress_affiliates_booted', $this );
	}

	public function admin_boot(): void {
		$this->boot();
		$this->privacy()->admin_hooks();
		$this->admin()->hooks();
		$this->product_fields()->hooks();
	}

	public function on_settings_saved(): void {
		delete_option( Tracking::REWRITE_OPTION );
	}

	public function opt( string $key, $default = null ) {
		return $this->module->get( $key, $default );
	}

	// ---- Collaborators ---------------------------------------------------------------------------------------

	public function repo(): Repository {
		if ( ! isset( $this->instances['repo'] ) ) {
			$this->instances['repo'] = new Repository();
		}
		return $this->instances['repo'];
	}

	public function tracking(): Tracking {
		return $this->get( Tracking::class );
	}

	public function attribution(): Attribution {
		return $this->get( Attribution::class );
	}

	public function ledger(): Ledger {
		return $this->get( Ledger::class );
	}

	public function payouts(): Payouts {
		return $this->get( Payouts::class );
	}

	public function portal(): Portal {
		return $this->get( Portal::class );
	}

	public function emails(): Emails {
		return $this->get( Emails::class );
	}

	public function privacy(): Privacy {
		return $this->get( Privacy::class );
	}

	public function admin(): AdminPage {
		return $this->get( AdminPage::class );
	}

	public function product_fields(): ProductFields {
		return $this->get( ProductFields::class );
	}

	/**
	 * @template T
	 * @param class-string<T> $class
	 * @return T
	 */
	private function get( string $class ) {
		if ( ! isset( $this->instances[ $class ] ) ) {
			$this->instances[ $class ] = new $class( $this );
		}
		return $this->instances[ $class ];
	}

	// ---- Shared helpers --------------------------------------------------------------------------------------

	/** Site secret for cookie signatures and IP/address hashes (never autoloaded). */
	public function secret(): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::SECRET_OPTION, $secret, false );
		}
		return $secret;
	}

	public function param(): string {
		$p = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $this->opt( 'param', 'ref' ) ) );
		return '' !== $p ? $p : 'ref';
	}

	public function cookie_name(): string {
		return (string) apply_filters( 'pagapress_affiliates_cookie_name', 'pagapress_aff' );
	}

	public function ttl(): int {
		return max( 1, (int) $this->opt( 'cookie_days', 30 ) ) * DAY_IN_SECONDS;
	}

	public function decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
	}

	public function currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD';
	}

	public static function client_ip(): string {
		$ip = class_exists( '\WC_Geolocation' ) ? \WC_Geolocation::get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		return (string) apply_filters( 'pagapress_affiliates_client_ip', $ip );
	}

	public static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
	}

	public function is_bot( string $ua ): bool {
		$bot = '' === trim( $ua );
		if ( ! $bot && class_exists( '\PagaPress\Modules\Recovery\BotShield' ) ) {
			$bot = \PagaPress\Modules\Recovery\BotShield::is_bot_ua( $ua );
		} elseif ( ! $bot ) {
			$bot = (bool) preg_match( '~(bot\b|bot/|crawl|spider|slurp|HeadlessChrome|python-|curl/|wget/)~i', $ua );
		}
		return (bool) apply_filters( 'pagapress_affiliates_is_bot', $bot, $ua );
	}

	/** Active affiliate for a ?ref= value (slug, or numeric id when allowed). */
	public function resolve_ref( string $ref ): ?array {
		$ref = strtolower( trim( $ref ) );
		if ( '' === $ref || strlen( $ref ) > 64 || ! preg_match( '/^[a-z0-9_-]+$/', $ref ) ) {
			return null;
		}
		$aff = $this->repo()->affiliate_by_slug( $ref );
		if ( ! $aff && ctype_digit( $ref ) && $this->opt( 'allow_id_refs', true ) ) {
			$aff = $this->repo()->affiliate( (int) $ref );
		}
		$aff = apply_filters( 'pagapress_affiliates_resolve_ref', $aff, $ref );
		return is_array( $aff ) && 'active' === ( $aff['status'] ?? '' ) ? $aff : null;
	}

	public function active_affiliate( int $id ): ?array {
		$aff = $id > 0 ? $this->repo()->affiliate( $id ) : null;
		return $aff && 'active' === $aff['status'] ? $aff : null;
	}

	/** Account, payout and billing emails of an affiliate (for self-referral checks). */
	public function affiliate_emails( array $aff ): array {
		$user   = get_userdata( (int) $aff['user_id'] );
		$emails = array( (string) $aff['payout_email'] );
		if ( $user ) {
			$emails[] = (string) $user->user_email;
			$emails[] = (string) get_user_meta( $user->ID, 'billing_email', true );
		}
		return array_values( array_unique( array_filter( $emails ) ) );
	}

	public function affiliate_address_hashes( array $aff ): array {
		$out = array();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$h = Fraud::address_hash(
				array(
					'address_1' => (string) get_user_meta( (int) $aff['user_id'], $type . '_address_1', true ),
					'postcode'  => (string) get_user_meta( (int) $aff['user_id'], $type . '_postcode', true ),
					'country'   => (string) get_user_meta( (int) $aff['user_id'], $type . '_country', true ),
				),
				$this->secret()
			);
			if ( '' !== $h ) {
				$out[] = $h;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Email used for payouts (payout email, falling back to the account email). */
	public function payout_email( array $aff ): string {
		if ( is_email( (string) $aff['payout_email'] ) ) {
			return (string) $aff['payout_email'];
		}
		$user = get_userdata( (int) $aff['user_id'] );
		return $user ? (string) $user->user_email : '';
	}

	/** @return array{text: string, changed: int} changed is 0 while nothing was ever typed. */
	public function payment_details( int $user_id ): array {
		$saved = $user_id > 0 ? get_user_meta( $user_id, self::DETAILS_META, true ) : null;
		return array(
			'text'    => is_array( $saved ) ? (string) ( $saved['text'] ?? '' ) : '',
			'changed' => is_array( $saved ) ? (int) ( $saved['changed'] ?? 0 ) : 0,
		);
	}

	/** Store what the affiliate typed; the date moves only when the text really changed. */
	public function save_payment_details( int $user_id, $text ): bool {
		$text = Explain::clean_details( $text );
		if ( $user_id <= 0 || $text === $this->payment_details( $user_id )['text'] ) {
			return false;
		}
		update_user_meta(
			$user_id,
			self::DETAILS_META,
			wp_slash(
				array(
					'text'    => $text,
					'changed' => time(),
				)
			)
		);
		return true;
	}

	/**
	 * Coupons linked to an affiliate.
	 *
	 * @return array[] [ ['id','code','auto_apply','type','amount'], ... ]
	 */
	public function coupons_for( int $affiliate_id ): array {
		$ids = get_posts(
			array(
				'post_type'        => 'shop_coupon',
				'post_status'      => 'publish',
				'numberposts'      => 50,
				'fields'           => 'ids',
				'meta_key'         => self::COUPON_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => (string) $affiliate_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$out = array();
		foreach ( (array) $ids as $id ) {
			$c = new \WC_Coupon( (int) $id );
			if ( ! $c->get_id() ) {
				continue;
			}
			$out[] = array(
				'id'         => $c->get_id(),
				'code'       => $c->get_code(),
				'auto_apply' => 'yes' === (string) $c->get_meta( self::AUTO_META ),
				'type'       => $c->get_discount_type(),
				'amount'     => (float) $c->get_amount(),
			);
		}
		return $out;
	}

	/** Affiliate (any status) linked to a coupon code. */
	public function affiliate_for_coupon( string $code ): ?array {
		if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return null;
		}
		$id = (int) wc_get_coupon_id_by_code( $code );
		if ( ! $id ) {
			return null;
		}
		$aff_id = (int) get_post_meta( $id, self::COUPON_META, true );
		return $aff_id > 0 ? $this->repo()->affiliate( $aff_id ) : null;
	}

	/**
	 * Link a coupon to an affiliate (creates it when missing).
	 *
	 * @return int Coupon id (0 on failure).
	 */
	public function link_coupon( int $affiliate_id, string $code, bool $auto_apply = true ): int {
		$code = wc_format_coupon_code( $code );
		if ( '' === $code ) {
			return 0;
		}
		$id     = (int) wc_get_coupon_id_by_code( $code );
		$coupon = new \WC_Coupon( $id ? $id : 0 );
		if ( ! $id ) {
			$coupon->set_code( $code );
			$coupon->set_discount_type( 'fixed_cart' === $this->opt( 'coupon_type' ) ? 'fixed_cart' : 'percent' );
			$coupon->set_amount( (float) $this->opt( 'coupon_amount', 10 ) );
			$coupon->set_description( __( 'Affiliate coupon (Paga)', 'paga' ) );
		} else {
			$owner = (int) $coupon->get_meta( self::COUPON_META );
			if ( $owner > 0 && $owner !== $affiliate_id && $this->repo()->affiliate( $owner ) ) {
				return 0; // Already belongs to another affiliate.
			}
		}
		$coupon->update_meta_data( self::COUPON_META, (string) $affiliate_id );
		$coupon->update_meta_data( self::AUTO_META, $auto_apply ? 'yes' : 'no' );
		return (int) $coupon->save();
	}

	/**
	 * Create the automatic coupon of a newly approved affiliate. Always a new coupon: the code comes from a name the
	 * applicant chose, so an existing shop coupon with that code must never become theirs.
	 *
	 * @return int Coupon id (0 on failure).
	 */
	public function create_auto_coupon( int $affiliate_id, string $slug ): int {
		foreach ( self::auto_coupon_codes( $slug, $affiliate_id ) as $code ) {
			if ( ! wc_get_coupon_id_by_code( wc_format_coupon_code( $code ) ) ) {
				return $this->link_coupon( $affiliate_id, $code, true );
			}
		}
		return 0;
	}

	/** Codes to try for an automatic coupon, best first. Pure. */
	public static function auto_coupon_codes( string $slug, int $affiliate_id ): array {
		$base = strtoupper( $slug );
		return array( $base, $base . '-' . $affiliate_id, $base . '-AFF' . $affiliate_id );
	}

	public function unlink_coupon( int $coupon_id ): void {
		$coupon = new \WC_Coupon( $coupon_id );
		if ( $coupon->get_id() ) {
			$coupon->delete_meta_data( self::COUPON_META );
			$coupon->delete_meta_data( self::AUTO_META );
			$coupon->save();
		}
	}

	public function link_for( array $aff, string $url = '' ): string {
		$url = '' !== $url ? $url : home_url( '/' );
		return add_query_arg( $this->param(), rawurlencode( (string) $aff['slug'] ), $url );
	}

	public function pretty_link( array $aff ): string {
		return home_url( '/' . $this->param() . '/' . rawurlencode( (string) $aff['slug'] ) . '/' );
	}

	public function affiliate_name( array $aff ): string {
		$user = get_userdata( (int) $aff['user_id'] );
		return $user ? (string) $user->display_name : '#' . (int) $aff['id'];
	}

	public static function log( string $message, string $level = 'info' ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, '[affiliates] ' . $message, array( 'source' => 'pagapress' ) );
		}
	}
}
