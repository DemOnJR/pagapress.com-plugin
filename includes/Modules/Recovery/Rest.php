<?php
/**
 * REST: pagapress/v1/recovery/carts (list, get, delete) for manage_woocommerce.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const NS = 'pagapress/v1';

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function can(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	public function routes(): void {
		register_rest_route(
			self::NS,
			'/recovery/carts',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_carts' ),
				'permission_callback' => array( $this, 'can' ),
				'args'                => array(
					'status'   => array( 'type' => 'string', 'enum' => array_merge( array( '' ), Status::all() ), 'default' => '' ),
					'search'   => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
					'after'    => array( 'type' => 'string', 'default' => '', 'pattern' => '^(\d{4}-\d{2}-\d{2})?$' ),
					'before'   => array( 'type' => 'string', 'default' => '', 'pattern' => '^(\d{4}-\d{2}-\d{2})?$' ),
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/recovery/carts/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_cart' ),
					'permission_callback' => array( $this, 'can' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_cart' ),
					'permission_callback' => array( $this, 'can' ),
				),
			)
		);
	}

	public function list_carts( \WP_REST_Request $request ): \WP_REST_Response {
		$result = $this->s->repo()->query(
			array(
				'status'   => (string) $request['status'],
				'search'   => (string) $request['search'],
				'from'     => (string) $request['after'],
				'to'       => (string) $request['before'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
			)
		);
		$response = new \WP_REST_Response( array_map( array( $this, 'prepare' ), $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, (int) $request['per_page'] ) ) ) );
		return $response;
	}

	public function get_cart( \WP_REST_Request $request ) {
		$cart = $this->s->repo()->find( (int) $request['id'] );
		if ( ! $cart ) {
			return new \WP_Error( 'pagapress_not_found', __( 'Cart not found.', 'pagapress' ), array( 'status' => 404 ) );
		}
		$data             = $this->prepare( $cart );
		$data['messages'] = array_map(
			static function ( $m ) {
				unset( $m['token_hash'] );
				return $m;
			},
			$this->s->repo()->messages_for( (int) $cart['id'] )
		);
		return new \WP_REST_Response( $data );
	}

	public function delete_cart( \WP_REST_Request $request ) {
		$cart = $this->s->repo()->find( (int) $request['id'] );
		if ( ! $cart ) {
			return new \WP_Error( 'pagapress_not_found', __( 'Cart not found.', 'pagapress' ), array( 'status' => 404 ) );
		}
		$this->s->repo()->delete( (int) $cart['id'] );
		return new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => (int) $cart['id'],
			)
		);
	}

	/** Public representation (no hashes / tokens / locks). */
	private function prepare( array $cart ): array {
		unset( $cart['token_hash'], $cart['ip_hash'], $cart['locked_until_gmt'], $cart['cart_hash'], $cart['session_key'] );
		return $cart;
	}
}
