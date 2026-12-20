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
		$range = \PagaPress\Admin\ToolStats::range( \PagaPress\Admin\ToolStats::days( array( 'days' => $days ) ), time(), \PagaPress\Admin\ToolStats::offset() );
		$stats = Repository::stats( $range['from'], $range['to'] );
		$tz    = wp_timezone_string();
		$rows  = array();
		foreach ( Repository::all() as $id => $rule ) {
			$status = 'paused' === $rule['status'] ? 'paused' : Schedule::status( $rule['schedule'], time(), $tz );
			if ( 'active' !== $status && 'paused' !== $status && in_array( $status, array( 'off_day', 'off_hours' ), true ) ) {
				$status = 'waiting';
			}
			$rows[] = array(
				'rule'    => $rule,
				'phase'   => RuleSchema::phase_of( $rule['type'] ),
				'state'   => $status,
				'invalid' => (bool) RuleSchema::errors( $rule ),
				'stats'   => $stats[ $id ] ?? array(
					'orders'   => 0,
					'discount' => 0.0,
					'revenue'  => 0.0,
				),
			);
		}
		return $rows;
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
			return new \WP_Error( 'pagapress_not_found', __( 'Promotion not found.', 'pagapress' ), array( 'status' => 404 ) );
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
