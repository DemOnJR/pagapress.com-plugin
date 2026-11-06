<?php
/**
 * Bot / spam / typo shield for captured contacts (pure, no WordPress calls).
 *
 * Inject configuration (blocklists, extra disposable domains, an optional MX checker callable).
 * check() returns ['ok' => bool, 'reason' => string, 'suggestion' => string].
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class BotShield {

	const REASON_HONEYPOT        = 'honeypot';
	const REASON_TOO_FAST        = 'too_fast';
	const REASON_BOT_UA          = 'bot_user_agent';
	const REASON_INVALID_EMAIL   = 'invalid_email';
	const REASON_DISPOSABLE      = 'disposable_domain';
	const REASON_BLOCKED_EMAIL   = 'blocked_email';
	const REASON_BLOCKED_DOMAIN  = 'blocked_domain';
	const REASON_BLOCKED_COUNTRY = 'blocked_country';
	const REASON_NO_MX           = 'no_mx';
	const REASON_RATE_LIMITED    = 'rate_limited';
	const REASON_CRAWLER_EMAIL   = 'crawler_email';

	/** User agents of crawlers / headless tools / HTTP libraries (case-insensitive). */
	const BOT_UA_PATTERN = '~(bot\b|bot/|crawl|spider|slurp|Storebot-Google|Google-InspectionTool|Google-Read-Aloud|GoogleOther|AdsBot|Mediapartners|APIs-Google|FeedFetcher|facebookexternalhit|meta-externalagent|Bytespider|GPTBot|ClaudeBot|CCBot|PetalBot|YandexBot|Baiduspider|DuckDuckBot|bingpreview|HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium|python-requests|python-urllib|aiohttp|httpx|curl/|wget/|Go-http-client|okhttp|axios/|node-fetch|undici|libwww-perl|Java/|Scrapy|Chrome-Lighthouse|PTST|uptime|pingdom|monitor)~i';

	/** E-mail domains used by crawlers that walk checkouts (Google Merchant Center storebot, etc.). */
	const CRAWLER_DOMAINS = array( 'storebotmail.joonix.net', 'joonix.net', 'example.com', 'example.org', 'example.net', 'test.com' );

	/** Small bundled disposable-domain list (filterable via the module). */
	const DISPOSABLE = array(
		'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamailblock.com', 'grr.la', 'sharklasers.com', 'pokemail.net', 'spam4.me',
		'10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org', 'temp-mail.io', 'tempmail.net', 'tempail.com', 'tempr.email', 'tmpmail.org', 'tmpmail.net',
		'yopmail.com', 'yopmail.fr', 'yopmail.net', 'trashmail.com', 'trashmail.de', 'getnada.com', 'nada.email', 'dispostable.com', 'maildrop.cc', 'throwawaymail.com',
		'fakeinbox.com', 'mintemail.com', 'mohmal.com', 'emailondeck.com', 'discard.email', 'mailnesia.com', 'mailcatch.com', 'spamgourmet.com', 'trbvm.com', 'moakt.com',
		'burnermail.io', 'mytemp.email', 'emailfake.com', 'crazymailing.com', 'mail.tm', 'inboxkitten.com', 'armyspy.com', 'cuvox.de', 'dayrep.com', 'einrot.com',
		'fleckens.hu', 'gustr.com', 'jourrapide.com', 'rhyta.com', 'superrito.com', 'teleworm.us', 'mailpoof.com', 'spambox.us', 'byom.de', 'wegwerfmail.de',
		'mvrht.net', 'emltmp.com', 'tempinbox.com', 'mailforspam.com', 'dropmail.me', 'luxusmail.org', 'mail-temp.com', 'minutemail.com', 'anonaddy.me', 'fexpost.com',
	);

	/** Popular mailbox providers used for "did you mean" suggestions. */
	const POPULAR = array(
		'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'yahoo.fr', 'yahoo.de', 'ymail.com', 'hotmail.com', 'hotmail.co.uk', 'hotmail.fr', 'hotmail.de', 'hotmail.it',
		'outlook.com', 'outlook.de', 'outlook.fr', 'live.com', 'live.co.uk', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'mail.com', 'gmx.com', 'gmx.de',
		'gmx.net', 'gmx.at', 'gmx.ch', 'web.de', 't-online.de', 'freenet.de', 'protonmail.com', 'proton.me', 'orange.fr', 'free.fr', 'laposte.net', 'sfr.fr', 'wanadoo.fr',
		'libero.it', 'virgilio.it', 'tiscali.it', 'btinternet.com', 'sky.com', 'comcast.net', 'verizon.net', 'att.net', 'sbcglobal.net', 'cox.net', 'charter.net',
		'bigpond.com', 'shaw.ca', 'rogers.com', 'seznam.cz', 'wp.pl', 'onet.pl', 'interia.pl', 'mail.ru', 'yandex.ru', 'yandex.com', 'zoho.com', 'hey.com', 'fastmail.com',
		'telenet.be', 'skynet.be', 'ziggo.nl', 'kpnmail.nl', 'xs4all.nl', 'bluewin.ch', 'outlook.es', 'telefonica.net', 'terra.com.br', 'uol.com.br', 'qq.com', '163.com',
	);

	/** TLD typos that are never what a shopper meant for a popular provider. */
	const BAD_TLDS = array( 'co', 'cm', 'con', 'cmo', 'om', 'comm', 'coom', 'vom', 'xom', 'ocm', 'c', 'cpm', 'cim', 'nte', 'nt', 'ner', 'nett', 'ogr', 'orh', 'dee', 'd' );

	/** @var array */
	private $cfg;

	/**
	 * @param array $cfg {
	 *   @type string[] $block_emails      Exact emails (case-insensitive).
	 *   @type string[] $block_domains     Domains; also blocks subdomains.
	 *   @type string[] $block_countries   ISO-2 codes.
	 *   @type string[] $disposable        Extra disposable domains.
	 *   @type bool     $block_disposable  Default true.
	 *   @type int      $min_fill_seconds  Minimum time from page load (default 2).
	 *   @type int      $rate_limit        Max captures per IP per window (0 = off).
	 *   @type callable|null $mx_checker   fn(string $domain): bool, null = skip MX check.
	 * }
	 */
	public function __construct( array $cfg = array() ) {
		$this->cfg = array_merge(
			array(
				'block_emails'     => array(),
				'block_domains'    => array(),
				'block_countries'  => array(),
				'disposable'       => array(),
				'block_disposable' => true,
				'min_fill_seconds' => 2,
				'rate_limit'       => 0,
				'mx_checker'       => null,
			),
			$cfg
		);
		$this->cfg['block_emails']    = self::list( $this->cfg['block_emails'] );
		$this->cfg['block_domains']   = array_map( static function ( $d ) { return ltrim( $d, '@*.' ); }, self::list( $this->cfg['block_domains'] ) );
		$this->cfg['block_countries'] = array_map( 'strtoupper', self::list( $this->cfg['block_countries'] ) );
		$this->cfg['disposable']      = array_merge( self::DISPOSABLE, self::list( $this->cfg['disposable'] ) );
	}

	/** Normalize textarea / CSV / array lists to lowercase unique values. */
	public static function list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,;]+/', $value );
		}
		$value = array_map( static function ( $v ) { return strtolower( trim( (string) $v ) ); }, (array) $value );
		return array_values( array_unique( array_filter( $value, 'strlen' ) ) );
	}

	/**
	 * Full check of one capture attempt.
	 *
	 * @param array $in {
	 *   @type string $email
	 *   @type string $user_agent
	 *   @type string $honeypot          Value of the hidden field (must be empty). null = not applicable (server-side capture).
	 *   @type float|null $elapsed       Seconds since page load; null = not applicable.
	 *   @type string $country           ISO-2 of the visitor/billing country.
	 *   @type int    $ip_count          Captures from this IP in the current window (including this one).
	 * }
	 */
	public function check( array $in ): array {
		$in = array_merge(
			array(
				'email'      => '',
				'user_agent' => '',
				'honeypot'   => null,
				'elapsed'    => null,
				'country'    => '',
				'ip_count'   => 0,
			),
			$in
		);

		if ( null !== $in['honeypot'] && '' !== trim( (string) $in['honeypot'] ) ) {
			return self::fail( self::REASON_HONEYPOT );
		}
		if ( self::is_bot_ua( (string) $in['user_agent'] ) ) {
			return self::fail( self::REASON_BOT_UA );
		}
		if ( null !== $in['elapsed'] && (float) $in['elapsed'] < (float) $this->cfg['min_fill_seconds'] ) {
			return self::fail( self::REASON_TOO_FAST );
		}
		if ( (int) $this->cfg['rate_limit'] > 0 && (int) $in['ip_count'] > (int) $this->cfg['rate_limit'] ) {
			return self::fail( self::REASON_RATE_LIMITED );
		}
		$country = strtoupper( (string) $in['country'] );
		if ( '' !== $country && in_array( $country, $this->cfg['block_countries'], true ) ) {
			return self::fail( self::REASON_BLOCKED_COUNTRY );
		}

		$email = strtolower( trim( (string) $in['email'] ) );
		if ( '' === $email ) {
			return array( 'ok' => true, 'reason' => '', 'suggestion' => '' );
		}
		$verdict = $this->check_email( $email );
		return $verdict;
	}

	/** E-mail only checks (syntax, crawler, blocklists, disposable, MX, typo suggestion). */
	public function check_email( string $email ): array {
		$email = strtolower( trim( $email ) );
		if ( ! self::is_valid_syntax( $email ) ) {
			return self::fail( self::REASON_INVALID_EMAIL, self::suggest( $email ) );
		}
		$domain = self::domain( $email );
		if ( self::matches_domain( $domain, self::CRAWLER_DOMAINS ) ) {
			return self::fail( self::REASON_CRAWLER_EMAIL );
		}
		if ( in_array( $email, $this->cfg['block_emails'], true ) ) {
			return self::fail( self::REASON_BLOCKED_EMAIL );
		}
		if ( self::matches_domain( $domain, $this->cfg['block_domains'] ) ) {
			return self::fail( self::REASON_BLOCKED_DOMAIN );
		}
		if ( $this->cfg['block_disposable'] && self::matches_domain( $domain, $this->cfg['disposable'] ) ) {
			return self::fail( self::REASON_DISPOSABLE );
		}
		$suggestion = self::suggest( $email );
		if ( '' === $suggestion && is_callable( $this->cfg['mx_checker'] ) && ! call_user_func( $this->cfg['mx_checker'], $domain ) ) {
			return self::fail( self::REASON_NO_MX );
		}
		return array(
			'ok'         => true,
			'reason'     => '',
			'suggestion' => $suggestion,
		);
	}

	public static function is_bot_ua( string $ua ): bool {
		$ua = trim( $ua );
		return '' === $ua || (bool) preg_match( self::BOT_UA_PATTERN, $ua );
	}

	/** Practical syntax check: one @, sane local part, dotted domain with a 2+ letter TLD, no consecutive dots. */
	public static function is_valid_syntax( string $email ): bool {
		if ( strlen( $email ) > 254 || substr_count( $email, '@' ) !== 1 ) {
			return false;
		}
		list( $local, $domain ) = explode( '@', $email );
		if ( '' === $local || strlen( $local ) > 64 || false !== strpos( $email, '..' ) || '.' === $local[0] || '.' === substr( $local, -1 ) ) {
			return false;
		}
		if ( ! preg_match( '/^[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]+$/i', $local ) ) {
			return false;
		}
		return (bool) preg_match( '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain );
	}

	public static function domain( string $email ): string {
		$at = strrpos( $email, '@' );
		return false === $at ? '' : strtolower( substr( $email, $at + 1 ) );
	}

	/** Domain equals or is a subdomain of an entry in $list. */
	public static function matches_domain( string $domain, array $list ): bool {
		foreach ( $list as $entry ) {
			$entry = strtolower( (string) $entry );
			if ( '' !== $entry && ( $domain === $entry || substr( $domain, -strlen( '.' . $entry ) ) === '.' . $entry ) ) {
				return true;
			}
		}
		return false;
	}

	public function is_disposable( string $domain ): bool {
		return self::matches_domain( strtolower( $domain ), $this->cfg['disposable'] );
	}

	/**
	 * "Did you mean" suggestion for common provider typos (gmial.com → gmail.com, gmail.co → gmail.com).
	 * Returns the full corrected address or '' when no confident suggestion exists.
	 */
	public static function suggest( string $email ): string {
		$email = strtolower( trim( $email ) );
		if ( substr_count( $email, '@' ) !== 1 ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email );
		$domain = rtrim( $domain, '.' );
		if ( '' === $local || '' === $domain || in_array( $domain, self::POPULAR, true ) ) {
			return '';
		}
		// Missing dot before tld: "gmailcom".
		foreach ( self::POPULAR as $p ) {
			if ( str_replace( '.', '', $p ) === $domain ) {
				return $local . '@' . $p;
			}
		}
		list( $sld, $tld ) = self::split( $domain );
		if ( '' === $sld ) {
			return '';
		}
		$best      = '';
		$best_dist = PHP_INT_MAX;
		foreach ( self::POPULAR as $p ) {
			list( $psld, $ptld ) = self::split( $p );
			if ( $sld === $psld ) {
				// Same provider name, different TLD: only correct obvious TLD typos (gmx.at is legit, gmail.co is not).
				if ( '' === $tld || in_array( $tld, self::BAD_TLDS, true ) || ( 1 === levenshtein( $tld, $ptld ) && ! self::looks_like_real_tld( $tld ) ) ) {
					$dist = levenshtein( $tld, $ptld );
					if ( $dist < $best_dist ) {
						$best      = $p;
						$best_dist = $dist;
					}
				}
				continue;
			}
			if ( $tld !== $ptld && ! in_array( $tld, self::BAD_TLDS, true ) ) {
				continue;
			}
			$len = strlen( $psld );
			$max = $len >= 6 ? 2 : ( $len >= 4 ? 1 : 0 );
			// Damerau-style: an adjacent transposition (gmial) counts as one edit.
			$dist = self::is_transposition( $sld, $psld ) ? 1 : levenshtein( $sld, $psld );
			if ( $dist > 0 && $dist <= $max && $dist < $best_dist && $sld[0] === $psld[0] ) {
				$best      = $p;
				$best_dist = $dist;
			}
		}
		return '' === $best ? '' : $local . '@' . $best;
	}

	private static function looks_like_real_tld( string $tld ): bool {
		return in_array( $tld, array( 'com', 'net', 'org', 'de', 'at', 'ch', 'fr', 'it', 'es', 'nl', 'be', 'uk', 'co.uk', 'ca', 'au', 'us', 'io', 'me', 'eu', 'pl', 'cz', 'ru', 'br', 'se', 'dk', 'no', 'fi', 'pt', 'ie' ), true );
	}

	private static function is_transposition( string $a, string $b ): bool {
		if ( strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$diff = array();
		for ( $i = 0, $n = strlen( $a ); $i < $n; $i++ ) {
			if ( $a[ $i ] !== $b[ $i ] ) {
				$diff[] = $i;
			}
		}
		return 2 === count( $diff ) && $diff[1] === $diff[0] + 1 && $a[ $diff[0] ] === $b[ $diff[1] ] && $a[ $diff[1] ] === $b[ $diff[0] ];
	}

	/** Split into [second-level name, tld] treating co.uk / com.br style suffixes as one tld. */
	private static function split( string $domain ): array {
		$parts = explode( '.', $domain );
		if ( count( $parts ) >= 3 && in_array( $parts[ count( $parts ) - 2 ], array( 'co', 'com', 'org', 'net' ), true ) && strlen( end( $parts ) ) === 2 ) {
			$tld = implode( '.', array_slice( $parts, -2 ) );
			$sld = implode( '.', array_slice( $parts, 0, -2 ) );
			return array( $sld, $tld );
		}
		if ( count( $parts ) < 2 ) {
			return array( $domain, '' );
		}
		$tld = array_pop( $parts );
		return array( implode( '.', $parts ), $tld );
	}

	private static function fail( string $reason, string $suggestion = '' ): array {
		return array(
			'ok'         => false,
			'reason'     => $reason,
			'suggestion' => $suggestion,
		);
	}
}
