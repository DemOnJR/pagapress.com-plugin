<?php
/**
 * Service container + shared helpers for the recovery module.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Services {

	const SECRET_OPTION = 'pagapress_rc_secret';

	/** @var Module */
	public $module;

	/** @var array */
	private $instances = array();

	/** @var bool */
	private $booted = false;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/** Hooks needed on every request (front, admin, cron, REST). */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		$this->capture()->hooks();
		$this->conversion()->hooks();
		$this->dispatcher()->hooks();
		$this->link()->hooks();
		$this->rest()->hooks();
		$this->sms_replies()->hooks();
		do_action( 'pagapress_recovery_booted', $this );
	}

	public function admin_boot(): void {
		// Conversion + scheduler must also run in admin (orders created/edited there). boot() is a no-op if already done.
		$this->boot();
		$this->admin_page()->hooks();
		$this->privacy()->admin_hooks();
	}

	public function opt( string $key, $default = null ) {
		return $this->module->get( $key, $default );
	}

	/** One of the module's texts() in the shopper's language. */
	public function text( string $key ): string {
		return \PagaPress\Settings::text( 'recovery', $key );
	}

	public function repo(): Repository {
		return $this->get( Repository::class );
	}

	public function capture(): Capture {
		return $this->get( Capture::class );
	}

	public function conversion(): Conversion {
		return $this->get( Conversion::class );
	}

	public function dispatcher(): Dispatcher {
		return $this->get( Dispatcher::class );
	}

	public function coupons(): Coupons {
		return $this->get( Coupons::class );
	}

	public function link(): Link {
		return $this->get( Link::class );
	}

	public function emails(): Emails {
		return $this->get( Emails::class );
	}

	public function webhooks(): Webhooks {
		return $this->get( Webhooks::class );
	}

	public function privacy(): Privacy {
		return $this->get( Privacy::class );
	}

	public function rest(): Rest {
		return $this->get( Rest::class );
	}

	public function payments(): Payments {
		return $this->get( Payments::class );
	}

	public function sms_replies(): SmsReplies {
		return $this->get( SmsReplies::class );
	}

	public function stats(): Stats {
		return $this->get( Stats::class );
	}

	public function admin_page(): Admin\Page {
		return $this->get( Admin\Page::class );
	}

	/**
	 * Message channels keyed by id. Third parties can add channels implementing ChannelInterface.
	 *
	 * @return Channels\ChannelInterface[]
	 */
	public function channels(): array {
		if ( ! isset( $this->instances['channels'] ) ) {
			$channels = array(
				'email' => new Channels\EmailChannel( $this ),
				'sms'   => new Channels\SmsChannel( $this, $this->sms_provider() ),
			);
			$channels = (array) apply_filters( 'pagapress_recovery_channels', $channels, $this );
			$this->instances['channels'] = array_filter(
				$channels,
				static function ( $c ) {
					return $c instanceof Channels\ChannelInterface;
				}
			);
		}
		return $this->instances['channels'];
	}

	public function sms_provider(): ?Channels\SmsProviderInterface {
		$provider = null;
		if ( $this->opt( 'twilio_sid' ) && $this->opt( 'twilio_token' ) && $this->opt( 'twilio_from' ) ) {
			$provider = new Channels\TwilioProvider( (string) $this->opt( 'twilio_sid' ), (string) $this->opt( 'twilio_token' ), (string) $this->opt( 'twilio_from' ) );
		}
		$provider = apply_filters( 'pagapress_recovery_sms_provider', $provider, $this );
		return $provider instanceof Channels\SmsProviderInterface ? $provider : null;
	}

	/** Site secret for token hashes, signatures and IP hashing (never autoloaded). */
	public function secret(): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::SECRET_OPTION, $secret, false );
		}
		return $secret;
	}

	public function webhook_secret(): string {
		$s = (string) $this->opt( 'webhook_secret', '' );
		return '' !== $s ? $s : hash_hmac( 'sha256', 'webhooks', $this->secret() );
	}

	/** Normalized sequence steps (1..5). */
	public function steps(): array {
		$steps = Sequence::normalize( $this->opt( 'sequence', Sequence::defaults() ) );
		return (array) apply_filters( 'pagapress_recovery_steps', $steps );
	}

	public function shield(): BotShield {
		$cfg = array(
			'block_emails'     => (string) $this->opt( 'block_emails', '' ),
			'block_domains'    => (string) $this->opt( 'block_domains', '' ),
			'block_countries'  => (string) $this->opt( 'block_countries', '' ),
			'disposable'       => (array) apply_filters( 'pagapress_recovery_disposable_domains', BotShield::list( (string) $this->opt( 'extra_disposable', '' ) ) ),
			'block_disposable' => (bool) $this->opt( 'block_disposable', true ),
			'min_fill_seconds' => (int) $this->opt( 'min_fill_seconds', 2 ),
			'rate_limit'       => (int) $this->opt( 'rate_limit', 20 ),
			'mx_checker'       => $this->opt( 'mx_check' ) ? array( $this, 'domain_has_mx' ) : null,
		);
		return new BotShield( (array) apply_filters( 'pagapress_recovery_bot_shield_config', $cfg ) );
	}

	/** Cached DNS check (1 day positive, 1 hour negative). */
	public function domain_has_mx( string $domain ): bool {
		$domain = strtolower( $domain );
		$key    = 'pagapress_rc_mx_' . md5( $domain );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'y' === $cached;
		}
		$ok = function_exists( 'checkdnsrr' ) ? ( checkdnsrr( $domain . '.', 'MX' ) || checkdnsrr( $domain . '.', 'A' ) ) : true;
		set_transient( $key, $ok ? 'y' : 'n', $ok ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $ok;
	}

	public static function now(): int {
		return time();
	}

	public static function gmt( ?int $ts = null ): string {
		return gmdate( 'Y-m-d H:i:s', null === $ts ? time() : $ts );
	}

	public static function ts( ?string $gmt ): int {
		if ( empty( $gmt ) || 0 === strpos( (string) $gmt, '0000' ) ) {
			return 0;
		}
		$t = strtotime( $gmt . ' UTC' );
		return false === $t ? 0 : $t;
	}

	/** Client IP (REMOTE_ADDR; proxies via the pagapress_recovery_client_ip filter or WC_Geolocation). */
	public static function client_ip(): string {
		$ip = class_exists( '\WC_Geolocation' ) ? \WC_Geolocation::get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		return (string) apply_filters( 'pagapress_recovery_client_ip', $ip );
	}

	public static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
	}

	/** Log to WooCommerce logs (source pagapress). */
	public static function log( string $message, string $level = 'info', array $context = array() ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, '[recovery] ' . $message, array_merge( array( 'source' => 'pagapress' ), $context ) );
		}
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
}
