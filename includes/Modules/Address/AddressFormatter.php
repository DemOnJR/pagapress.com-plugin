<?php
/**
 * Maps a geocoder result to WooCommerce address fields, per country. Pure PHP (no WordPress calls).
 *
 * - Keeps house numbers and flat/unit numbers (falls back to what the customer typed when the provider
 *   only matched the street — the classic "autocomplete dropped my house/flat number" bug).
 * - House-number-first (US, GB, AU, CA, FR, …) vs street-first (DE, NL, AT, CH, PL, IT, ES, BE, SE, NO, DK, FI, …).
 * - Postcode, city and state code mapping (WooCommerce state codes are injected, e.g. US/CA/AU).
 *
 * Normalized place shape (see from_photon() / from_google()):
 *   housenumber, street, unit, name, postcode, city, district, locality, county, state, state_code,
 *   country_code, type, osm_key
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Address;

defined( 'ABSPATH' ) || exit;

final class AddressFormatter {

	const HOUSENUMBER_FIRST = array( 'US', 'GB', 'AU', 'CA', 'FR', 'IE', 'NZ', 'ZA', 'IN', 'SG', 'MY', 'PH', 'LU', 'HK', 'IL', 'TH', 'MT', 'CY' );

	const STREET_FIRST = array( 'DE', 'NL', 'AT', 'CH', 'PL', 'IT', 'ES', 'BE', 'SE', 'NO', 'DK', 'FI', 'CZ', 'SK', 'HU', 'PT', 'BR', 'MX', 'AR', 'CL', 'CO', 'HR', 'SI', 'RO', 'GR', 'TR', 'EE', 'LV', 'LT', 'IS', 'RS', 'BG', 'LI', 'UA' );

	/** Street-first countries that write "Street, 5". */
	const COMMA_COUNTRIES = array( 'ES', 'IT', 'PT', 'BR', 'MX', 'AR', 'CL', 'CO' );

	/** Countries where postcodes are written upper-case. */
	const UPPER_POSTCODE = array( 'GB', 'CA', 'NL', 'IE', 'MT' );

	/** @var array<string,array<string,string>> country => [ code => name ] (WC()->countries->get_states()). */
	private $states;

	/** @var string[] */
	private $hn_first;

	/**
	 * @param array      $states   WooCommerce states (country => code => name).
	 * @param array|null $hn_first Override house-number-first country list.
	 */
	public function __construct( array $states = array(), ?array $hn_first = null ) {
		$this->states   = $states;
		$this->hn_first = null === $hn_first ? self::HOUSENUMBER_FIRST : array_map( 'strtoupper', $hn_first );
	}

	public function housenumber_first( string $country ): bool {
		$country = strtoupper( $country );
		if ( in_array( $country, $this->hn_first, true ) ) {
			return true;
		}
		return false; // Street-first is the most common convention elsewhere (and the default for unknown countries).
	}

	/**
	 * @param array  $place            Normalized provider result.
	 * @param string $query            What the customer typed (used to recover house/flat numbers).
	 * @param string $fallback_country Country selected in the form.
	 * @return array{address_1:string,address_2:string,city:string,state:string,postcode:string,country:string}
	 */
	public function format( array $place, string $query = '', string $fallback_country = '' ): array {
		$p       = array_merge( self::blank(), array_map( array( __CLASS__, 'clean' ), $place ) );
		$country = strtoupper( '' !== $p['country_code'] ? $p['country_code'] : $fallback_country );
		if ( 'UK' === $country ) {
			$country = 'GB';
		}

		$street = $p['street'];
		if ( '' === $street && 'street' === $p['type'] ) {
			$street = $p['name']; // Photon puts a street's name in "name".
		}
		$hn   = $p['housenumber'];
		$unit = $p['unit'];

		$typed = self::parse_query( $query, $this->housenumber_first( $country ) );
		if ( '' === $hn && '' !== $street && '' !== $typed['housenumber'] ) {
			$hn = $typed['housenumber'];
		}
		if ( '' === $unit && '' !== $typed['unit'] ) {
			$unit = $typed['unit'];
		}
		// A unit written in the house number ("12/3", "12-3") stays part of it: that is how NL/AT/PL write it.

		$line1 = $this->street_line( $country, $street, $hn );
		if ( '' === $line1 ) {
			$line1 = '' !== $p['name'] ? $p['name'] : '';
		} elseif ( '' === $hn && '' !== $p['name'] && self::is_building_name( $p ) && false === stripos( $line1, $p['name'] ) ) {
			// UK/IE house names: "Rose Cottage, High Street".
			$line1 = $p['name'] . ', ' . $line1;
		}

		$city = $p['city'];
		foreach ( array( 'locality', 'district' ) as $fallback ) {
			if ( '' === $city ) {
				$city = $p[ $fallback ];
			}
		}

		$postcode = $p['postcode'];
		if ( in_array( $country, self::UPPER_POSTCODE, true ) ) {
			$postcode = strtoupper( $postcode );
		}

		return array(
			'address_1' => $line1,
			'address_2' => $unit,
			'city'      => $city,
			'state'     => $this->state_code( $country, $p['state'], $p['state_code'], $p['county'] ),
			'postcode'  => $postcode,
			'country'   => $country,
		);
	}

	/**
	 * Whether the chosen street still needs its house number: neither the suggestion nor what was typed has one.
	 *
	 * @param array  $place            Normalized provider result.
	 * @param string $query            What the customer typed.
	 * @param string $fallback_country Country selected in the form.
	 * @return string '' when nothing is missing, else where the number is written: 'before' or 'after' the street.
	 */
	public function missing_number( array $place, string $query = '', string $fallback_country = '' ): string {
		$p       = array_merge( self::blank(), array_map( array( __CLASS__, 'clean' ), $place ) );
		$country = strtoupper( '' !== $p['country_code'] ? $p['country_code'] : $fallback_country );
		$country = 'UK' === $country ? 'GB' : $country;
		$street  = '' === $p['street'] && 'street' === $p['type'] ? $p['name'] : $p['street'];
		// A place without a street, or a named house ("Rose Cottage"), has no number to ask for.
		if ( '' === $street || '' !== $p['housenumber'] || ( '' !== $p['name'] && self::is_building_name( $p ) ) ) {
			return '';
		}
		$first = $this->housenumber_first( $country );
		if ( '' !== self::parse_query( $query, $first )['housenumber'] ) {
			return '';
		}
		return $first ? 'before' : 'after';
	}

	public function street_line( string $country, string $street, string $hn ): string {
		if ( '' === $street ) {
			return '';
		}
		if ( '' === $hn ) {
			return $street;
		}
		if ( $this->housenumber_first( $country ) ) {
			return $hn . ' ' . $street;
		}
		return in_array( strtoupper( $country ), self::COMMA_COUNTRIES, true ) ? $street . ', ' . $hn : $street . ' ' . $hn;
	}

	/**
	 * Map a provider state to a WooCommerce state code. Tries: exact code, state name, county name
	 * (IT/ES provinces). Countries without a state list keep the provider's name.
	 */
	public function state_code( string $country, string $state, string $code = '', string $county = '' ): string {
		$list = $this->states[ strtoupper( $country ) ] ?? array();
		if ( ! is_array( $list ) || ! $list ) {
			// GB/IE "County" field: the county ("Greater London") fits better than the nation ("England").
			if ( in_array( strtoupper( $country ), array( 'GB', 'IE' ), true ) ) {
				return $county;
			}
			return $state;
		}
		$code = strtoupper( trim( $code ) );
		if ( '' !== $code ) {
			if ( isset( $list[ $code ] ) ) {
				return $code;
			}
			// "US-CA" / "CA-ON" style ISO 3166-2.
			$short = preg_replace( '/^[A-Z]{2}-/', '', $code );
			if ( isset( $list[ $short ] ) ) {
				return $short;
			}
		}
		foreach ( array( $state, $county ) as $name ) {
			if ( '' === $name ) {
				continue;
			}
			if ( isset( $list[ strtoupper( $name ) ] ) ) {
				return strtoupper( $name );
			}
			$needle = self::fold( $name );
			foreach ( $list as $k => $label ) {
				if ( self::fold( (string) $label ) === $needle ) {
					return (string) $k;
				}
			}
			// "Provincia di Roma" / "Community of Madrid" → contains the label.
			foreach ( $list as $k => $label ) {
				$folded = self::fold( (string) $label );
				if ( strlen( $folded ) >= 4 && false !== strpos( $needle, $folded ) ) {
					return (string) $k;
				}
			}
		}
		return '';
	}

	/**
	 * Extract unit and house number from what the customer typed.
	 *
	 * @return array{housenumber:string,unit:string}
	 */
	public static function parse_query( string $query, bool $hn_first ): array {
		$q    = trim( preg_replace( '/\s+/u', ' ', $query ) );
		$unit = '';
		if ( preg_match( '/(?:^|[\s,])((?:flat|apt\.?|apartment|unit|suite|ste\.?|room|wohnung|whg\.?|appartement|app\.?|piso|interno|int\.?|lgh\.?|lejl\.?)\s*[0-9]+[a-z]?|#\s*[0-9]+[a-z]?)(?=$|[\s,])/iu', $q, $m ) ) {
			$unit = trim( $m[1] );
			$q    = trim( str_replace( $m[1], '', $q ), " ,\t" );
		}
		$hn = '';
		if ( $hn_first ) {
			if ( preg_match( '/^(\d{1,5}[a-z]?(?:\s?[-\/]\s?\d{1,4}[a-z]?)?)(?=[\s,]|$)/iu', $q, $m ) ) {
				$hn = $m[1];
			}
		} elseif ( preg_match( '/\p{L}[\p{L}\p{M}\.\'\- ]*?[\s,]+(\d{1,4}\s?[a-z]?(?:[-\/]\d{1,4}[a-z]?)?)(?=\s*(?:,|$|\s\d{4,}|\s\p{L}{2,}))/iu', $q, $m ) ) {
			$hn = $m[1];
		}
		return array(
			'housenumber' => (string) preg_replace( '/\s+/', '', $hn ),
			'unit'        => $unit,
		);
	}

	private static function is_building_name( array $p ): bool {
		return in_array( $p['osm_key'], array( 'building', 'place' ), true ) && ! preg_match( '/^\d/', $p['name'] );
	}

	/** Lowercase + strip common diacritics for comparisons. */
	public static function fold( string $s ): string {
		$map = array(
			'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a',
			'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ę' => 'e',
			'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
			'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'ő' => 'o',
			'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ű' => 'u',
			'ç' => 'c', 'č' => 'c', 'ć' => 'c', 'ñ' => 'n', 'ń' => 'n', 'š' => 's', 'ś' => 's', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
			'ł' => 'l', 'ř' => 'r', 'ß' => 'ss',
		);
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s = strtr( $s, $map );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
	}

	private static function clean( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/* ------------------------------------------------------------------
	 * Provider normalizers
	 * ---------------------------------------------------------------- */

	private static function blank(): array {
		return array_fill_keys( array( 'housenumber', 'street', 'unit', 'name', 'postcode', 'city', 'district', 'locality', 'county', 'state', 'state_code', 'country_code', 'country', 'type', 'osm_key' ), '' );
	}

	/** Photon GeoJSON feature (or its "properties"). */
	public static function from_photon( array $feature ): array {
		$p   = isset( $feature['properties'] ) && is_array( $feature['properties'] ) ? $feature['properties'] : $feature;
		$out = self::blank();
		foreach ( array( 'housenumber', 'street', 'name', 'postcode', 'city', 'district', 'locality', 'county', 'state', 'country', 'type', 'osm_key' ) as $k ) {
			$out[ $k ] = self::clean( $p[ $k ] ?? '' );
		}
		$out['country_code'] = strtoupper( self::clean( $p['countrycode'] ?? '' ) );
		if ( '' === $out['city'] && in_array( $out['type'], array( 'city', 'locality' ), true ) ) {
			$out['city'] = $out['name'];
		}
		return $out;
	}

	/**
	 * Google Places API (New) addressComponents: [ {longText, shortText, types[]} ].
	 * Also accepts the legacy shape {long_name, short_name, types}.
	 */
	public static function from_google( array $components ): array {
		$out = self::blank();
		foreach ( $components as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$types = (array) ( $c['types'] ?? array() );
			$long  = self::clean( $c['longText'] ?? ( $c['long_name'] ?? '' ) );
			$short = self::clean( $c['shortText'] ?? ( $c['short_name'] ?? '' ) );
			if ( in_array( 'street_number', $types, true ) ) {
				$out['housenumber'] = $long;
			} elseif ( in_array( 'route', $types, true ) ) {
				$out['street'] = $long;
			} elseif ( in_array( 'subpremise', $types, true ) ) {
				$out['unit'] = $long;
			} elseif ( in_array( 'premise', $types, true ) ) {
				$out['name'] = $long;
			} elseif ( in_array( 'postal_code', $types, true ) ) {
				$out['postcode'] = $long;
			} elseif ( in_array( 'locality', $types, true ) ) {
				$out['city'] = $long;
			} elseif ( in_array( 'postal_town', $types, true ) ) {
				$out['locality'] = $long; // UK post town: used when there is no locality.
			} elseif ( in_array( 'sublocality', $types, true ) || in_array( 'sublocality_level_1', $types, true ) ) {
				$out['district'] = $long;
			} elseif ( in_array( 'administrative_area_level_1', $types, true ) ) {
				$out['state']      = $long;
				$out['state_code'] = $short;
			} elseif ( in_array( 'administrative_area_level_2', $types, true ) ) {
				$out['county'] = $long;
			} elseif ( in_array( 'country', $types, true ) ) {
				$out['country_code'] = strtoupper( $short );
			}
		}
		if ( '' !== $out['unit'] && preg_match( '/^\d+[a-z]?$/i', $out['unit'] ) ) {
			$out['unit'] = '#' . $out['unit'];
		}
		$out['type']    = '' !== $out['housenumber'] ? 'house' : ( '' !== $out['street'] ? 'street' : 'other' );
		$out['osm_key'] = '' !== $out['name'] ? 'building' : '';
		return $out;
	}

	/** Suggestion label parts: [main, secondary]. */
	public function label( array $place, array $fields ): array {
		$main = $fields['address_1'];
		if ( '' === $main ) {
			$main = self::clean( $place['name'] ?? '' );
		}
		$secondary = trim( implode( ' ', array_filter( array( $fields['postcode'], $fields['city'] ) ) ) );
		$country   = self::clean( $place['country'] ?? '' );
		if ( '' !== $country ) {
			$secondary = trim( $secondary . ', ' . $country, ', ' );
		}
		return array( $main, $secondary );
	}
}
