<?php
/**
 * Address autocomplete for the classic and block checkout.
 *
 * Providers:
 *  - Photon (OpenStreetMap, keyless, default) proxied through wc-ajax=pagapress_address_search with a
 *    transient cache and a per-IP rate limit; the server URL is configurable for self-hosted Photon.
 *  - Google Places API (New), optional, called from the browser with the merchant's key and session tokens;
 *    the chosen place's components are formatted by our server (wc-ajax=pagapress_address_format, no external call).
 *
 * Formatting (house/flat numbers, street order, state codes) lives in AddressFormatter (unit-tested).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Address;

use PagaPress\Ajax;
use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

class Module extends AbstractModule {

	/** Off until the store owner switches it on: suggestions come from an external service (Photon or Google). */
	public function enabled_by_default(): bool {
		return false;
	}

	const ID = 'address';

	const PHOTON_DEFAULT = 'https://photon.komoot.io';

	/** Languages the public Photon instance supports. */
	const PHOTON_LANGS = array( 'de', 'en', 'fr' );

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Address autocomplete', 'paga' );
	}

	public function description(): string {
		return __( 'Keyless address autocomplete (OpenStreetMap/Photon) or Google Places, with country-aware formatting that keeps house and flat numbers. Works on the classic and block checkout.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function defaults(): array {
		return array(
			'provider'      => 'photon',
			'photon_url'    => self::PHOTON_DEFAULT,
			'google_key'    => '',
			'sections'      => array( 'billing', 'shipping' ),
			'min_chars'     => 3,
			'max_results'   => 6,
			'postcode_city' => true,
			'rate_limit'    => 30,
			'cache_hours'   => 24,
		);
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'Provider', 'paga' ) ),
			array(
				'key'     => 'provider',
				'type'    => 'select',
				'label'   => __( 'Autocomplete provider', 'paga' ),
				'options' => array(
					'photon' => __( 'OpenStreetMap via Photon (free, no API key)', 'paga' ),
					'google' => __( 'Google Places API (New) — needs an API key', 'paga' ),
				),
			),
			array( 'key' => 'photon_url', 'type' => 'url', 'label' => __( 'Photon server URL', 'paga' ), 'placeholder' => self::PHOTON_DEFAULT, 'help' => __( 'Default: the public komoot instance (fair use). Enter your own Photon server for high traffic. Requests are proxied and cached by your site, so customer IPs are not sent to the provider.', 'paga' ) ),
			array( 'key' => 'google_key', 'type' => 'text', 'label' => __( 'Google API key', 'paga' ), 'help' => __( 'Enable "Places API (New)" for this key and restrict it to your domain (HTTP referrer). The key is used in the browser with session tokens.', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Behaviour', 'paga' ) ),
			array(
				'key'     => 'sections',
				'type'    => 'multiselect',
				'label'   => __( 'Use on', 'paga' ),
				'options' => array(
					'billing'  => __( 'Billing address', 'paga' ),
					'shipping' => __( 'Shipping address', 'paga' ),
				),
			),
			array( 'key' => 'min_chars', 'type' => 'number', 'label' => __( 'Characters before searching', 'paga' ), 'min' => 2, 'max' => 10 ),
			array( 'key' => 'max_results', 'type' => 'number', 'label' => __( 'Suggestions shown', 'paga' ), 'min' => 3, 'max' => 10 ),
			array( 'key' => 'postcode_city', 'type' => 'checkbox', 'label' => __( 'Fill in the city from the postcode', 'paga' ), 'help' => __( 'When a customer types a postcode and the city is empty, the city is looked up (OpenStreetMap).', 'paga' ) ),
			array( 'key' => 'rate_limit', 'type' => 'number', 'label' => __( 'Lookups per minute per visitor', 'paga' ), 'min' => 5, 'max' => 300, 'help' => __( 'Protects your Photon quota from bots. IP addresses are hashed, never stored.', 'paga' ) ),
			array( 'key' => 'cache_hours', 'type' => 'number', 'label' => __( 'Cache results (hours)', 'paga' ), 'min' => 0, 'max' => 720 ),
		);
	}

	public function boot(): void {
		Ajax::front( 'address_search', array( $this, 'ajax_search' ) );
		Ajax::front( 'address_format', array( $this, 'ajax_format' ) );
		Ajax::front( 'address_postcode', array( $this, 'ajax_postcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------- */

	private function provider(): string {
		$p = (string) $this->opt( 'provider' );
		if ( 'google' === $p && '' === trim( (string) $this->opt( 'google_key' ) ) ) {
			$p = 'photon'; // No key: fall back to the keyless provider (P7).
		}
		/**
		 * Filter the active autocomplete provider (photon | google).
		 *
		 * @param string $p Provider.
		 */
		return (string) apply_filters( 'pagapress_address_provider', $p );
	}

	/** Allowed selling + shipping countries (codes). */
	private function allowed_countries(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return array();
		}
		return array_values( array_unique( array_merge( array_keys( WC()->countries->get_allowed_countries() ), array_keys( WC()->countries->get_shipping_countries() ) ) ) );
	}

	private function formatter(): AddressFormatter {
		$states = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states() : array();
		/**
		 * Countries that write the house number before the street (e.g. "10 Downing Street").
		 *
		 * @param string[] $countries ISO codes.
		 */
		$hn_first = (array) apply_filters( 'pagapress_address_housenumber_first_countries', AddressFormatter::HOUSENUMBER_FIRST );
		return new AddressFormatter( $states, $hn_first );
	}

	private function lang(): string {
		$lang = strtolower( substr( (string) determine_locale(), 0, 2 ) );
		return in_array( $lang, self::PHOTON_LANGS, true ) ? $lang : 'default';
	}

	private function photon_base(): string {
		$url = trim( (string) $this->opt( 'photon_url' ) );
		$url = '' !== $url ? $url : self::PHOTON_DEFAULT;
		/**
		 * Filter the Photon server base URL.
		 *
		 * @param string $url Base URL, e.g. https://photon.komoot.io.
		 */
		return untrailingslashit( (string) apply_filters( 'pagapress_address_photon_url', esc_url_raw( $url ) ) );
	}

	/** Per-IP (hashed) requests per minute. Sends 429 and exits when exceeded. */
	private function rate_limit(): void {
		$limit = max( 5, (int) $this->opt( 'rate_limit' ) );
		$ip    = class_exists( '\WC_Geolocation' ) ? \WC_Geolocation::get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		$key   = 'pagapress_addr_rl_' . md5( wp_hash( $ip ) . '|' . floor( time() / 60 ) );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			wp_send_json_error( array( 'message' => __( 'Too many address lookups. Please type your address.', 'paga' ) ), 429 );
		}
		set_transient( $key, $count + 1, 90 );
	}

	/** Validate a requested country against allowed ones ('' = any allowed). */
	private function request_country(): string {
		$country = isset( $_POST['country'] ) ? strtoupper( sanitize_key( wp_unslash( $_POST['country'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in callers.
		$allowed = $this->allowed_countries();
		if ( '' !== $country && $allowed && ! in_array( $country, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'We do not ship to this country.', 'paga' ) ), 400 );
		}
		return $country;
	}

	/**
	 * GET Photon /api and return features (cached).
	 *
	 * @param array $params q, limit, layer[], countrycode[].
	 */
	private function photon( array $params, int $ttl ): array {
		$parts = array();
		foreach ( $params as $k => $v ) {
			foreach ( (array) $v as $one ) {
				$parts[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $one );
			}
		}
		$url   = $this->photon_base() . '/api/?' . implode( '&', $parts );
		$cache = 'pagapress_addr_' . md5( $url );
		if ( $ttl > 0 ) {
			$hit = get_transient( $cache );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 5,
				'user-agent' => 'Paga/' . PAGAPRESS_VERSION . ' (' . home_url( '/' ) . ')',
				'headers'    => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Paga address: Photon request failed: ' . ( is_wp_error( $res ) ? $res->get_error_message() : wp_remote_retrieve_response_code( $res ) ), array( 'source' => 'pagapress' ) );
			}
			return array();
		}
		$json     = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$features = isset( $json['features'] ) && is_array( $json['features'] ) ? $json['features'] : array();
		if ( $ttl > 0 ) {
			set_transient( $cache, $features, $ttl );
		}
		return $features;
	}

	/* ------------------------------------------------------------------
	 * Endpoints
	 * ---------------------------------------------------------------- */

	/** wc-ajax=pagapress_address_search: q, country → [{id, main, secondary, fields}]. */
	public function ajax_search(): void {
		Ajax::verify();
		$this->rate_limit();
		$q       = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_search() via Ajax::verify().
		$country = $this->request_country();
		$len     = function_exists( 'mb_strlen' ) ? mb_strlen( $q ) : strlen( $q );
		if ( $len < max( 2, (int) $this->opt( 'min_chars' ) ) || $len > 200 ) {
			wp_send_json_success( array( 'results' => array() ) );
		}
		$allowed = $this->allowed_countries();
		$codes   = '' !== $country ? array( $country ) : ( count( $allowed ) <= 15 ? $allowed : array() );
		$max     = max( 3, min( 10, (int) $this->opt( 'max_results' ) ) );

		$params = array(
			'q'     => $q,
			'limit' => $max + 6,
			'lang'  => $this->lang(),
			'layer' => array( 'house', 'street' ),
		);
		if ( $codes ) {
			$params['countrycode'] = $codes;
		}
		/**
		 * Filter the Photon search parameters.
		 *
		 * @param array  $params  Query args (array values become repeated params).
		 * @param string $q       Query.
		 * @param string $country Selected country.
		 */
		$params   = (array) apply_filters( 'pagapress_address_photon_params', $params, $q, $country );
		$features = $this->photon( $params, (int) $this->opt( 'cache_hours' ) * HOUR_IN_SECONDS );

		$formatter = $this->formatter();
		$results   = array();
		$seen      = array();
		foreach ( $features as $feature ) {
			if ( ! is_array( $feature ) ) {
				continue;
			}
			$place  = AddressFormatter::from_photon( $feature );
			$fields = $formatter->format( $place, $q, $country );
			if ( '' === $fields['address_1'] || ( $allowed && ! in_array( $fields['country'], $allowed, true ) ) || ( '' !== $country && $fields['country'] !== $country ) ) {
				continue;
			}
			$dedupe = strtolower( $fields['address_1'] . '|' . $fields['postcode'] . '|' . $fields['city'] );
			if ( isset( $seen[ $dedupe ] ) ) {
				continue;
			}
			$seen[ $dedupe ] = true;
			list( $main, $secondary ) = $formatter->label( $place, $fields );
			$results[] = array(
				'id'        => 'p' . count( $results ),
				'main'      => $main,
				'secondary' => $secondary,
				/**
				 * Filter the Woo fields produced for one suggestion.
				 *
				 * @param array $fields address_1, address_2, city, state, postcode, country.
				 * @param array $place  Normalized provider place.
				 */
				'fields'    => (array) apply_filters( 'pagapress_address_fields', $fields, $place ),
			);
			if ( count( $results ) >= $max ) {
				break;
			}
		}
		wp_send_json_success( array( 'results' => $results ) );
	}

	/** wc-ajax=pagapress_address_format: Google addressComponents → Woo fields (no external request). */
	public function ajax_format(): void {
		Ajax::verify();
		$this->rate_limit();
		$country = $this->request_country();
		$q       = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_format() via Ajax::verify().
		$raw     = isset( $_POST['components'] ) ? json_decode( wp_unslash( (string) $_POST['components'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_format() via Ajax::verify(). JSON, each value sanitized below.
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid address.', 'paga' ) ), 400 );
		}
		$components = array();
		foreach ( array_slice( $raw, 0, 40 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$components[] = array(
				'longText'  => sanitize_text_field( (string) ( $c['longText'] ?? '' ) ),
				'shortText' => sanitize_text_field( (string) ( $c['shortText'] ?? '' ) ),
				'types'     => array_map( 'sanitize_key', array_slice( (array) ( $c['types'] ?? array() ), 0, 10 ) ),
			);
		}
		$place  = AddressFormatter::from_google( $components );
		$fields = $this->formatter()->format( $place, $q, $country );
		$allowed = $this->allowed_countries();
		if ( $allowed && ! in_array( $fields['country'], $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'We do not ship to this country.', 'paga' ) ), 400 );
		}
		wp_send_json_success( array( 'fields' => (array) apply_filters( 'pagapress_address_fields', $fields, $place ) ) );
	}

	/** wc-ajax=pagapress_address_postcode: postcode + country → city/state (OpenStreetMap). */
	public function ajax_postcode(): void {
		Ajax::verify();
		$this->rate_limit();
		$country  = $this->request_country();
		$postcode = isset( $_POST['postcode'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['postcode'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in ajax_postcode() via Ajax::verify().
		if ( '' === $country || strlen( $postcode ) < 3 || strlen( $postcode ) > 12 ) {
			wp_send_json_success( array( 'city' => '' ) );
		}
		$features = $this->photon(
			array(
				'q'           => $postcode,
				'limit'       => 8,
				'lang'        => $this->lang(),
				'countrycode' => array( $country ),
			),
			7 * DAY_IN_SECONDS
		);
		$norm  = static function ( $s ) {
			return strtoupper( preg_replace( '/[\s\-]/', '', (string) $s ) );
		};
		$city  = '';
		$state = '';
		foreach ( $features as $f ) {
			$p = isset( $f['properties'] ) && is_array( $f['properties'] ) ? $f['properties'] : array();
			if ( strtoupper( (string) ( $p['countrycode'] ?? '' ) ) !== $country ) {
				continue;
			}
			$is_pc = 'postcode' === ( $p['osm_value'] ?? '' ) && $norm( $p['name'] ?? '' ) === $norm( $postcode );
			$has   = $norm( $p['postcode'] ?? '' ) === $norm( $postcode );
			if ( ! $is_pc && ! $has ) {
				continue;
			}
			$place = AddressFormatter::from_photon( $p );
			$city  = '' !== $place['city'] ? $place['city'] : ( '' !== $place['locality'] ? $place['locality'] : $place['district'] );
			$state = $this->formatter()->state_code( $country, $place['state'], '', $place['county'] );
			if ( '' !== $city ) {
				break;
			}
		}
		wp_send_json_success(
			array(
				'city'  => $city,
				'state' => $state,
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Assets
	 * ---------------------------------------------------------------- */

	public function enqueue(): void {
		if ( 'checkout' !== Context::page_type() ) {
			return;
		}
		$sections = array_values( array_intersect( (array) $this->opt( 'sections' ), array( 'billing', 'shipping' ) ) );
		if ( ! $sections ) {
			return;
		}
		$provider = $this->provider();
		Assets::style( 'pagapress-address', 'css/address/address.css' );
		Assets::script( 'pagapress-address', 'js/address/address.js' );
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries : null;
		Assets::add_front_data(
			self::ID,
			array(
				'provider'     => $provider,
				'googleKey'    => 'google' === $provider ? (string) $this->opt( 'google_key' ) : '',
				'sections'     => $sections,
				'minChars'     => max( 2, (int) $this->opt( 'min_chars' ) ),
				'maxResults'   => max( 3, min( 10, (int) $this->opt( 'max_results' ) ) ),
				'postcodeCity' => (bool) $this->opt( 'postcode_city' ),
				'lang'         => strtolower( substr( (string) determine_locale(), 0, 2 ) ),
				'allowed'      => array(
					'billing'  => $countries ? array_keys( $countries->get_allowed_countries() ) : array(),
					'shipping' => $countries ? array_keys( $countries->get_shipping_countries() ) : array(),
				),
				'i18n'         => array(
					/* translators: %d: number of suggestions. */
					'results'     => __( '%d address suggestions available. Use the up and down arrow keys to review, Enter to select.', 'paga' ),
					'noResults'   => __( 'No address suggestions.', 'paga' ),
					/* translators: %s: address. */
					'filled'      => __( 'Address filled in: %s', 'paga' ),
					/* translators: %s: city. */
					'cityFilled'  => __( 'City filled in: %s', 'paga' ),
					'listLabel'   => __( 'Address suggestions', 'paga' ),
					'osm'         => __( 'OpenStreetMap contributors', 'paga' ),
					'google'      => __( 'powered by Google', 'paga' ),
				),
			)
		);
	}
}
