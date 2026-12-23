<?php
/**
 * Admin REST API (namespace pagapress/v1, capability manage_woocommerce).
 *
 *   GET    /promotions               list (rules + status + usage stats)
 *   POST   /promotions               create / update (body = rule)
 *   DELETE /promotions/{id}          delete
 *   GET    /promotions/search?q=     product search for the rule editor
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const NS = 'pagapress/v1';

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function can(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	public function routes(): void {
		register_rest_route(
			self::NS,
			'/promotions',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list' ),
					'permission_callback' => array( $this, 'can' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/promotions/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/promotions/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => array( 'q' => array( 'sanitize_callback' => 'sanitize_text_field' ) ),
			)
		);
	}

	/**
	 * Rules with status and usage for the last $days local days (the page's range switch).
	 *
	 * @param int $days 7|30|90.
	 */
	public static function rows( int $days = 30 ): array {
		$range = \PagaPress\Admin\ToolStats::range( \PagaPress\Admin\ToolStats::days( array( 'days' => $days ) ), time(), wp_timezone() );
		$stats = Repository::stats( $range['from'], $range['to'] );
		$tz    = wp_timezone_string();
		$rows  = array();
		foreach ( Repository::all() as $id => $rule ) {
			$status = 'paused' === $rule['status'] ? 'paused' : Schedule::status( $rule['schedule'], time(), $tz );
			if ( 'active' !== $status && 'paused' !== $status && in_array( $status, array( 'off_day', 'off_hours' ), true ) ) {
				$status = 'waiting';
			}
			$used   = $stats[ $id ] ?? array(
				'orders'   => 0,
				'discount' => 0.0,
				'revenue'  => 0.0,
			);
			$rows[] = array(
				'rule'    => $rule,
				'names'   => self::names( $rule ),
				'when'    => self::when_text( $rule['schedule'] ),
				'money'   => array(
					'discount' => html_entity_decode( \PagaPress\Admin\ToolStats::money( (float) $used['discount'] ), ENT_QUOTES, 'UTF-8' ),
					'revenue'  => html_entity_decode( \PagaPress\Admin\ToolStats::money( (float) $used['revenue'] ), ENT_QUOTES, 'UTF-8' ),
				),
				'phase'   => RuleSchema::phase_of( $rule['type'] ),
				'state'   => 'active' === $status && Limits::used_up( $rule ) ? 'used' : $status,
				'used'    => Limits::has( $rule ) ? self::used_text( $rule ) : '',
				'problem' => Repository::problem( $rule ),
				'stats'   => $used,
			);
		}
		return $rows;
	}

	/** The names of the products and categories a rule uses, for the editor's search boxes. */
	private static function names( array $rule ): array {
		$out = array(
			'products'   => array(),
			'categories' => array(),
		);
		$ids = RuleSchema::referenced( $rule );
		foreach ( $ids['products'] as $id ) {
			$product = wc_get_product( $id );
			/* translators: %d: number of something that no longer exists */
			$out['products'][ $id ] = $product ? html_entity_decode( wp_strip_all_tags( $product->get_formatted_name() ), ENT_QUOTES, 'UTF-8' ) : sprintf( __( 'Deleted (#%d)', 'paga' ), $id );
		}
		foreach ( $ids['categories'] as $id ) {
			$term = get_term( $id, 'product_cat' );
			/* translators: %d: number of something that no longer exists */
			$out['categories'][ $id ] = $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : sprintf( __( 'Deleted (#%d)', 'paga' ), $id );
		}
		return $out;
	}

	/** How far a promotion with a limit is, in a few words. */
	private static function used_text( array $rule ): string {
		$used = Limits::used( (int) $rule['id'] )['all'];
		if ( $rule['limits']['total'] ) {
			/* translators: 1: orders so far, 2: the most orders that can have it */
			return sprintf( __( 'Used by %1$s of %2$s orders', 'paga' ), number_format_i18n( $used ), number_format_i18n( $rule['limits']['total'] ) );
		}
		/* translators: %s: orders so far */
		return sprintf( _n( 'Used by %s order', 'Used by %s orders', $used, 'paga' ), number_format_i18n( $used ) );
	}

	/** A schedule in the shop's own date format, e.g. "From 3 May until 9 May, Monday". */
	private static function when_text( array $s ): string {
		global $wp_locale;
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$parts  = array();
		if ( '' !== $s['start'] ) {
			/* translators: %s: date and time */
			$parts[] = sprintf( __( 'from %s', 'paga' ), mysql2date( $format, $s['start'] . ':00' ) );
		}
		if ( '' !== $s['end'] ) {
			/* translators: %s: date and time */
			$parts[] = sprintf( __( 'until %s', 'paga' ), mysql2date( $format, $s['end'] . ':00' ) );
		}
		if ( $s['days'] ) {
			$days = array();
			foreach ( $s['days'] as $d ) {
				$days[] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $d % 7 ) );
			}
			$parts[] = implode( ' ', $days );
		}
		if ( '' !== $s['from'] || '' !== $s['to'] ) {
			$parts[] = ( '' !== $s['from'] ? $s['from'] : '00:00' ) . "\u{2013}" . ( '' !== $s['to'] ? $s['to'] : '24:00' );
		}
		return $parts ? implode( ', ', $parts ) : __( 'Always', 'paga' );
	}

	public function list( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( array( 'rows' => self::rows( (int) $request->get_param( 'days' ) ) ) );
	}

	public function save( \WP_REST_Request $request ) {
		$raw  = $request->get_json_params();
		$raw  = is_array( $raw ) ? $raw : array();
		$rule = RuleSchema::normalize( $raw );
		$errs = RuleSchema::errors( $rule );
		if ( $errs ) {
			return new \WP_Error( 'pagapress_invalid_rule', implode( ' ', $errs ), array( 'status' => 400, 'errors' => $errs ) );
		}
		$saved = Repository::save( $rule );
		return rest_ensure_response(
			array(
				'rule' => $saved,
				'rows' => self::rows( (int) $request->get_param( 'days' ) ),
			)
		);
	}

	public function delete( \WP_REST_Request $request ) {
		if ( ! Repository::delete( (int) $request['id'] ) ) {
			return new \WP_Error( 'pagapress_not_found', __( 'Promotion not found.', 'paga' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'rows' => self::rows( (int) $request->get_param( 'days' ) ) ) );
	}

	public function search( \WP_REST_Request $request ): \WP_REST_Response {
		$q   = (string) $request['q'];
		$ids = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $q ) ) );
		$out = array();
		$products = $ids && ctype_digit( str_replace( array( ',', ' ' ), '', $q ) )
			? array_filter( array_map( 'wc_get_product', $ids ) )
			: wc_get_products(
				array(
					's'      => $q,
					'limit'  => 15,
					'status' => array( 'publish', 'private' ),
					'type'   => array( 'simple', 'variable', 'variation', 'subscription', 'variable-subscription' ),
				)
			);
		foreach ( (array) $products as $p ) {
			if ( $p instanceof \WC_Product ) {
				$out[] = array(
					'id'   => $p->get_id(),
					'name' => wp_strip_all_tags( $p->get_formatted_name() ),
				);
			}
		}
		return rest_ensure_response( $out );
	}
}
