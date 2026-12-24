<?php
/**
 * All of Paga's settings as one file, and back: to keep them safe, or to move them from a test shop to the live one.
 *
 * Not in the file: orders, carts, figures, affiliates, blocked customers, and passwords and keys of other services.
 * Products, categories and pages have other numbers in another shop, so the file also says what they are (SKU, address,
 * name). Whatever is not found here is left out, and an offer that needs it is loaded switched off.
 *
 * @package PagaPress
 */

namespace PagaPress;

use PagaPress\Modules\AbstractModule;
use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Bumps\Repository as Bumps;
use PagaPress\Modules\Delivery\Service as Delivery;
use PagaPress\Modules\Fields\Module as FieldsModule;
use PagaPress\Modules\Promotions\Repository as Promotions;
use PagaPress\Modules\Upsells\Offers;
use PagaPress\Modules\Upsells\Rules as OfferRules;
use PagaPress\Modules\Upsells\ThankYouContent;

defined( 'ABSPATH' ) || exit;

final class Backup {

	const TYPE   = 'paga-settings';
	const FORMAT = 1;
	/** Option: what was here before the last file was loaded. */
	const BEFORE = 'pagapress_backup_before';

	/** Settings that belong to one shop, by module: neither saved nor changed. */
	const STAY = array(
		'diagnostics' => array( 'safe_mode', 'bypass_public', 'delete_data', 'debug_log' ),
		'address'     => array( 'google_key' ),
		'recovery'    => array( 'twilio_sid', 'twilio_token', 'twilio_from', 'webhook_urls', 'webhook_secret' ),
		'guard'       => array( 'behind_proxy', 'allow_ips' ),
	);

	/** Which settings hold numbers of products, categories, pages or pictures. */
	const KINDS = array(
		'product'  => array( 'offer_id', 'product_id', 'products', 'exclude_products', 'get_products', 'recs_products' ),
		'category' => array( 'categories', 'exclude_categories', 'include_categories', 'get_categories' ),
		'page'     => array( 'hide_pages' ),
		'image'    => array( 'image_id' ),
	);

	/** Conditions keep their numbers under 'value', and say what they are under 'type'. */
	const CONDITIONS = array(
		'products'            => 'product',
		'product_in_cart'     => 'product',
		'any_product_in_cart' => 'product',
		'categories'          => 'category',
		'category_in_cart'    => 'category',
		'cart_product'        => 'product', // Checkout fields.
		'cart_category'       => 'category',
	);

	/** Parts of a file in the order they are shown: key => name. */
	public static function labels(): array {
		return array(
			'settings'   => __( 'Settings and texts of all tools, and which tools are on', 'paga' ),
			'fields'     => __( 'Checkout fields', 'paga' ),
			'delivery'   => __( 'Delivery times, pickup places and holidays', 'paga' ),
			'promotions' => __( 'Promotions', 'paga' ),
			'bumps'      => __( 'Order bumps', 'paga' ),
			'offers'     => __( 'After-purchase offers', 'paga' ),
			'thankyou'   => __( 'Thank-you content', 'paga' ),
		);
	}

	/* ------------------------------------------------------------------
	 * Numbers of products, categories and pages
	 * ---------------------------------------------------------------- */

	/**
	 * Replace every number of a product, category, page or picture. Pure.
	 *
	 * @param mixed    $data Part of a file.
	 * @param callable $map  function( string $kind, int $id ): int, where 0 = not here.
	 * @param string   $kind Kind of the numbers in $data, '' for none.
	 * @return mixed
	 */
	public static function map_ids( $data, callable $map, string $kind = '' ) {
		if ( ! is_array( $data ) ) {
			return '' !== $kind && is_numeric( $data ) && (int) $data > 0 ? $map( $kind, (int) $data ) : $data;
		}
		if ( '' !== $kind ) {
			return array_values( array_filter( array_map( static function ( $v ) use ( $map, $kind ) { return is_numeric( $v ) && (int) $v > 0 ? $map( $kind, (int) $v ) : 0; }, $data ) ) );
		}
		foreach ( $data as $key => $value ) {
			$of = '';
			foreach ( self::KINDS as $name => $keys ) {
				$of = in_array( $key, $keys, true ) ? $name : $of;
			}
			if ( 'value' === $key && isset( $data['type'] ) && is_string( $data['type'] ) ) {
				$of = self::CONDITIONS[ $data['type'] ] ?? '';
			} elseif ( is_string( $key ) && preg_match( '/^(tier\d+)_value$/', $key, $m ) && 'free_gift' === ( $data[ $m[1] . '_type' ] ?? '' ) ) {
				$of = 'product'; // The gift of a side cart goal.
			}
			$data[ $key ] = self::map_ids( $value, $map, $of );
		}
		return $data;
	}

	/** What a number stands for in this shop: [ slug, name, sku ]; null when it is gone. */
	private static function describe( string $kind, int $id ): ?array {
		if ( 'category' === $kind ) {
			$term = get_term( $id, 'product_cat' );
			return $term instanceof \WP_Term ? array( 'slug' => $term->slug, 'name' => $term->name, 'sku' => '' ) : null;
		}
		$post  = get_post( $id );
		$types = array( 'product' => array( 'product', 'product_variation' ), 'page' => array( 'page' ), 'image' => array( 'attachment' ) );
		if ( ! $post || ! in_array( $post->post_type, $types[ $kind ], true ) || 'trash' === $post->post_status ) {
			return null;
		}
		return array( 'slug' => $post->post_name, 'name' => wp_strip_all_tags( $post->post_title ), 'sku' => 'product' === $kind ? (string) get_post_meta( $id, '_sku', true ) : '' );
	}

	/**
	 * The number of the same thing in this shop, 0 when it is not here.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Number in the file.
	 * @param array  $was  What it was there: slug, name, sku.
	 * @param bool   $own  The file is from this shop: the same number with one thing in common is the same product, also
	 *                     when it got another address since.
	 */
	private static function find( string $kind, int $id, array $was, bool $own ): int {
		$here = self::describe( $kind, $id );
		$slug = (string) ( $was['slug'] ?? '' );
		$sku  = (string) ( $was['sku'] ?? '' );
		if ( $own && $here && ( $here['slug'] === $slug || $here['name'] === (string) ( $was['name'] ?? '' ) || ( '' !== $sku && $here['sku'] === $sku ) ) ) {
			return $id;
		}
		if ( $here && '' !== $slug && $here['slug'] === $slug && ( '' === $sku || $here['sku'] === $sku ) ) {
			return $id;
		}
		if ( '' !== $sku ) {
			$found = (int) wc_get_product_id_by_sku( $sku );
			if ( $found ) {
				return $found;
			}
		}
		if ( '' === $slug ) {
			return 0;
		}
		if ( 'category' === $kind ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			return $term ? (int) $term->term_id : 0;
		}
		$types = array( 'product' => array( 'product', 'product_variation' ), 'page' => array( 'page' ), 'image' => array( 'attachment' ) );
		$ids   = get_posts( array( 'post_type' => $types[ $kind ], 'name' => $slug, 'post_status' => 'image' === $kind ? 'inherit' : array( 'publish', 'private', 'draft' ), 'numberposts' => 1, 'fields' => 'ids' ) );
		return $ids ? (int) $ids[0] : 0;
	}

	/* ------------------------------------------------------------------
	 * Save
	 * ---------------------------------------------------------------- */

	/** Everything, ready for the file. */
	public static function export(): array {
		$parts = array(
			'settings'   => self::export_settings(),
			'fields'     => self::json_option( FieldsModule::OPTION ),
			'delivery'   => Delivery::config(),
			'promotions' => array_values( Promotions::all() ),
			'bumps'      => Bumps::all(),
			'offers'     => self::offers(),
			'thankyou'   => self::json_option( ThankYouContent::OPTION ),
		);
		$refs = array();
		self::map_ids(
			$parts,
			static function ( string $kind, int $id ) use ( &$refs ) {
				$what = self::describe( $kind, $id );
				if ( $what ) {
					$refs[ $kind ][ $id ] = $what;
				}
				return $id;
			}
		);
		return array(
			'type'    => self::TYPE,
			'format'  => self::FORMAT,
			'version' => PAGAPRESS_VERSION,
			'shop'    => home_url(),
			'date'    => gmdate( 'c' ),
			'parts'   => $parts,
			'refs'    => $refs,
		);
	}

	private static function export_settings(): array {
		$all = Settings::all();
		$out = array( 'modules' => array(), 'values' => array() );
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			$out['modules'][ $id ] = Settings::module_enabled( $id );
			$out['values'][ $id ]  = array_diff_key( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array(), array_flip( self::staying( $id, $module ) ) );
		}
		$out['values'][ Texts::KEY ] = isset( $all[ Texts::KEY ] ) && is_array( $all[ Texts::KEY ] ) ? $all[ Texts::KEY ] : array();
		return $out;
	}

	/** Settings of a module that are not moved: those above, and every password field. */
	private static function staying( string $id, $module ): array {
		$keys = self::STAY[ $id ] ?? array();
		foreach ( $module->fields() as $field ) {
			if ( 'secret' === ( $field['type'] ?? '' ) ) {
				$keys[] = $field['key'];
			}
		}
		return array_unique( $keys );
	}

	private static function json_option( string $name ): array {
		$raw = get_option( $name, '' );
		$raw = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		return is_array( $raw ) ? $raw : array();
	}

	private static function offers(): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => Offers::CPT, 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'numberposts' => 500, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) ) as $id ) {
			$offer = Offers::get( (int) $id );
			if ( $offer ) {
				$out[] = $offer;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Read a file
	 * ---------------------------------------------------------------- */

	/**
	 * Is this one of our files? Pure.
	 *
	 * @return array|string The file, or 'file' (something else) | 'newer' (made by a later format).
	 */
	public static function read( string $text ) {
		$file = json_decode( preg_replace( '/^\xEF\xBB\xBF/', '', $text ), true );
		if ( ! is_array( $file ) || self::TYPE !== ( $file['type'] ?? '' ) || ! isset( $file['parts'] ) || ! is_array( $file['parts'] ) ) {
			return 'file';
		}
		if ( (int) ( $file['format'] ?? 0 ) > self::FORMAT ) {
			return 'newer';
		}
		$file['refs']  = isset( $file['refs'] ) && is_array( $file['refs'] ) ? $file['refs'] : array();
		$file['parts'] = array_filter( array_intersect_key( $file['parts'], array_flip( array( 'settings', 'fields', 'delivery', 'promotions', 'bumps', 'offers', 'thankyou' ) ) ), 'is_array' );
		return $file;
	}

	/** How many there are of each part; null for parts that are not a list. */
	public static function counts( array $file ): array {
		$out = array();
		foreach ( $file['parts'] as $key => $part ) {
			$out[ $key ] = in_array( $key, array( 'promotions', 'bumps', 'offers', 'thankyou' ), true ) ? count( $part ) : null;
		}
		return $out;
	}

	/** Was the file made in this shop? */
	private static function is_own( array $file ): bool {
		return home_url() === ( $file['shop'] ?? '' );
	}

	/** Products, categories and pages of the file that are not in this shop: names. */
	public static function missing( array $file ): array {
		$out = array();
		$own = self::is_own( $file );
		foreach ( array( 'product', 'category', 'page' ) as $kind ) {
			foreach ( isset( $file['refs'][ $kind ] ) && is_array( $file['refs'][ $kind ] ) ? $file['refs'][ $kind ] : array() as $id => $was ) {
				if ( is_array( $was ) && ! self::find( $kind, (int) $id, $was, $own ) ) {
					$out[] = sanitize_text_field( (string) ( $was['name'] ?? $id ) );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/* ------------------------------------------------------------------
	 * Load
	 * ---------------------------------------------------------------- */

	/**
	 * Load parts of a file. Promotions and offers with the same name are changed, others are added, none is deleted.
	 *
	 * @param array    $file From read().
	 * @param string[] $want Parts.
	 * @param bool     $back Put back what was here a moment ago: every number is right as it is.
	 * @return array [ 'off' => names of what was loaded switched off, 'added' => [ part => ids ] ]
	 */
	public static function load( array $file, array $want, bool $back = false ): array {
		$lost = 0;
		$seen = array();
		$own  = self::is_own( $file );
		$map  = static function ( string $kind, int $id ) use ( $file, $own, $back, &$lost, &$seen ) {
			if ( $back ) {
				return $id;
			}
			if ( ! isset( $seen[ $kind ][ $id ] ) ) {
				// Unknown to the file: it was deleted before the file was made. Here it stays as it was; elsewhere the
				// number could be another product.
				$was                  = $file['refs'][ $kind ][ $id ] ?? null;
				$seen[ $kind ][ $id ] = is_array( $was ) ? self::find( $kind, $id, $was, $own ) : ( $own ? $id : 0 );
			}
			$lost += $seen[ $kind ][ $id ] || 'image' === $kind ? 0 : 1;
			return $seen[ $kind ][ $id ];
		};
		$done = array( 'off' => array(), 'added' => array() );
		foreach ( $file['parts'] as $key => $part ) {
			if ( ! in_array( $key, $want, true ) ) {
				continue;
			}
			if ( in_array( $key, array( 'promotions', 'bumps', 'offers' ), true ) ) {
				self::load_list( $key, $part, $map, $lost, $done, $back );
				continue;
			}
			if ( 'thankyou' === $key ) {
				foreach ( $part as $i => $block ) {
					$before = $lost;
					$block  = is_array( $block ) ? self::map_ids( $block, $map ) : array();
					if ( $lost > $before && ! empty( $block['enabled'] ) ) {
						$block['enabled'] = false; // Without its product it would show on every order.
						$done['off'][]    = sanitize_text_field( (string) ( ! empty( $block['title'] ) ? $block['title'] : ( $block['heading'] ?? '' ) ) );
					}
					$part[ $i ] = $block;
				}
				ThankYouContent::save( self::clean( $part ) );
				continue;
			}
			if ( 'fields' === $key ) {
				foreach ( $part as $section => $list ) {
					foreach ( is_array( $list ) ? $list : array() as $i => $field ) {
						$before = $lost;
						$field  = is_array( $field ) ? self::map_ids( $field, $map ) : array();
						if ( $lost > $before && empty( $field['hidden'] ) ) {
							$field['hidden'] = true; // Its rule has no product here: it would show at the wrong time, or never.
							$done['off'][]   = sanitize_text_field( (string) ( ! empty( $field['label'] ) ? $field['label'] : ( $field['key'] ?? '' ) ) );
						}
						$part[ $section ][ $i ] = $field;
					}
				}
				$fields = Plugin::instance()->module( 'fields' );
				if ( $fields instanceof FieldsModule ) {
					$fields->save_config( $part );
				}
				continue;
			}
			$only = isset( $part['values']['recovery']['include_categories'] ) ? (array) $part['values']['recovery']['include_categories'] : array();
			$part = self::map_ids( $part, $map );
			if ( 'settings' === $key ) {
				if ( $only && empty( $part['values']['recovery']['include_categories'] ) && ! empty( $part['modules']['recovery'] ) ) {
					$part['modules']['recovery'] = false; // No category left means every cart: the shop has to choose again first.
					$done['off'][]               = __( 'Cart recovery', 'paga' );
				}
				self::load_settings( $part );
			} elseif ( 'delivery' === $key ) {
				Delivery::save_config( $part );
			}
		}
		return $done;
	}

	/** Promotions, order bumps or offers, one by one. */
	private static function load_list( string $key, array $list, callable $map, int &$lost, array &$done, bool $back ): void {
		$have = array(); // Name => ids here.
		$here = array(); // Id => name here.
		foreach ( 'promotions' === $key ? Promotions::all() : ( 'bumps' === $key ? Bumps::all() : self::offers() ) as $one ) {
			$have[ sanitize_text_field( (string) ( $one['title'] ?? $one['name'] ?? '' ) ) ][] = (int) $one['id'];
			$here[ (int) $one['id'] ] = sanitize_text_field( (string) ( $one['title'] ?? $one['name'] ?? '' ) );
		}
		foreach ( $list as $one ) {
			if ( ! is_array( $one ) ) {
				continue;
			}
			$before = $lost;
			$old    = (int) ( $one['id'] ?? 0 );
			$one    = self::map_ids( $one, $map );
			$gone   = $lost > $before;
			$name   = sanitize_text_field( (string) ( $one['title'] ?? $one['name'] ?? '' ) );
			// Putting back: the same one, also when it was given another name since.
			$called = $back && isset( $here[ $old ] ) ? $here[ $old ] : $name;
			$ids    = $have[ $called ] ?? array();
			$at     = array_search( $old, $ids, true );
			$at     = false === $at ? array_key_first( $ids ) : $at;
			$id     = null === $at ? 0 : $ids[ $at ];
			if ( null !== $at ) {
				unset( $have[ $called ][ $at ] );
			}
			// A list of products that lost its products would mean "all products": never let that run by itself.
			if ( $gone ) {
				$done['off'][] = $name;
			}
			if ( 'promotions' === $key ) {
				$one['id']     = $id;
				$one['name']   = $name;
				$one['status'] = $gone ? 'paused' : ( $one['status'] ?? 'paused' );
				$new           = (int) Promotions::save( $one )['id'];
			} elseif ( 'bumps' === $key ) {
				$config           = BumpConfig::sanitize( isset( $one['config'] ) && is_array( $one['config'] ) ? $one['config'] : array() );
				$config['active'] = $config['active'] && ! $gone;
				$new              = Bumps::save( $id, $name, $config );
			} else {
				$new = self::save_offer( $id, $name, $one, $gone );
			}
			if ( ! $id && $new ) {
				$done['added'][ $key ][] = $new;
			}
		}
	}

	private static function save_offer( int $id, string $name, array $o, bool $off ): int {
		$post = array( 'post_type' => Offers::CPT, 'post_title' => wp_slash( $name ), 'post_status' => ! $off && 'publish' === ( $o['status'] ?? '' ) ? 'publish' : 'draft' );
		$id   = $id ? wp_update_post( $post + array( 'ID' => $id ) ) : wp_insert_post( $post );
		if ( ! $id || is_wp_error( $id ) ) {
			return 0;
		}
		$type = (string) ( $o['discount_type'] ?? '' );
		$meta = array(
			'product_id'     => absint( $o['product_id'] ?? 0 ),
			'discount_type'  => in_array( $type, OfferRules::DISCOUNT_TYPES, true ) ? $type : 'percent',
			'discount_value' => max( 0.0, (float) ( $o['discount'] ?? 0 ) ),
			'headline'       => sanitize_text_field( (string) ( $o['headline'] ?? '' ) ),
			'copy'           => wp_kses_post( (string) ( $o['copy'] ?? '' ) ),
			'priority'       => (int) ( $o['priority'] ?? 10 ),
			'skip_in_order'  => ! empty( $o['skip_in_order'] ) ? '1' : '0',
			'conditions'     => OfferRules::normalize_conditions( $o['conditions'] ?? array() ),
		);
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, '_pagapress_' . $key, wp_slash( $value ) );
		}
		Offers::flush();
		return (int) $id;
	}

	/** Strings without scripts, numbers and switches as they are. Plain text is not touched: "&" must stay "&". */
	private static function clean( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'clean' ), $value );
		}
		return is_string( $value ) ? ( false === strpos( $value, '<' ) ? $value : wp_kses_post( $value ) ) : ( is_scalar( $value ) ? $value : null );
	}

	private static function load_settings( array $part ): void {
		$values  = isset( $part['values'] ) && is_array( $part['values'] ) ? $part['values'] : array();
		$enabled = isset( $part['modules'] ) && is_array( $part['modules'] ) ? $part['modules'] : array();
		$all     = Settings::all();
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			if ( isset( $enabled[ $id ] ) ) {
				$all['modules'][ $id ] = (bool) $enabled[ $id ];
			}
			if ( ! isset( $values[ $id ] ) || ! is_array( $values[ $id ] ) ) {
				continue; // A tool the other shop did not have yet.
			}
			$staying = array_flip( self::staying( $id, $module ) );
			$new     = array_diff_key( $values[ $id ], $staying );
			$schema  = array_filter( $module->fields(), static function ( $f ) use ( $new ) { return isset( $f['key'] ) && array_key_exists( $f['key'], $new ); } );
			$known   = Settings::sanitize( $schema, wp_slash( $new ), $module->defaults() );
			$old     = isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : array();
			$all[ $id ] = array_intersect_key( $old, $staying ) + $known + self::clean( array_diff_key( $new, $known ) );
		}
		if ( isset( $values[ Texts::KEY ] ) && is_array( $values[ Texts::KEY ] ) ) {
			$all[ Texts::KEY ] = array_filter( array_map( static function ( $t ) { return is_string( $t ) ? sanitize_text_field( $t ) : null; }, $values[ Texts::KEY ] ), 'is_string' );
		}
		update_option( Settings::OPTION, $all, false );
		Settings::flush_cache();
		Install::create_tables();
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			/** This action is documented in includes/Admin/Admin.php */
			do_action( 'pagapress_settings_saved_' . $id, Settings::module( $id ) );
		}
	}

	/* ------------------------------------------------------------------
	 * And back
	 * ---------------------------------------------------------------- */

	/** Load a file, after putting aside what is here now. */
	public static function replace( array $file, array $want ): array {
		$before = self::export();
		$before['parts'] = array_intersect_key( $before['parts'], array_flip( $want ) );
		$done   = self::load( $file, $want );
		update_option( self::BEFORE, array( 'file' => $before, 'added' => $done['added'], 'time' => time() ), false );
		return $done;
	}

	/** When a file was last loaded; 0 when there is nothing to put back. */
	public static function before(): int {
		$b = get_option( self::BEFORE );
		return is_array( $b ) && isset( $b['file']['parts'] ) ? (int) ( $b['time'] ?? 0 ) : 0;
	}

	/** Put back what was here, and take away what the file added. */
	public static function undo(): bool {
		$b = get_option( self::BEFORE );
		if ( ! is_array( $b ) || ! isset( $b['file']['parts'] ) ) {
			return false;
		}
		foreach ( $b['added'] as $key => $ids ) {
			foreach ( $ids as $id ) {
				if ( 'promotions' === $key ) {
					Promotions::delete( (int) $id );
				} elseif ( 'bumps' === $key ) {
					Bumps::delete( (int) $id );
				} elseif ( Offers::CPT === get_post_type( (int) $id ) ) {
					wp_delete_post( (int) $id, true );
				}
			}
		}
		Offers::flush();
		self::load( $b['file'], array_keys( $b['file']['parts'] ), true );
		delete_option( self::BEFORE );
		return true;
	}
}
