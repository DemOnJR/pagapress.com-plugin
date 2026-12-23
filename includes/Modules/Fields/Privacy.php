<?php
/**
 * Answers to the shop's own checkout questions in WooCommerce's personal data export and erasure: WooCommerce only
 * knows its own fields. Runs while the tool is off, too: the answers are still on the orders.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	/** Where WooCommerce keeps the answers given on the Checkout block, on orders and on customers. */
	const BLOCK_PREFIXES = array( '_wc_other/', '_wc_billing/', '_wc_shipping/' );

	/** @var callable(): array<string,array> Own fields by key, as set up now. */
	private $fields;

	public function __construct( callable $fields ) {
		$this->fields = $fields;
	}

	public function hooks(): void {
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( $this, 'export_order' ), 10, 2 );
		add_filter( 'woocommerce_privacy_export_customer_personal_data', array( $this, 'export_customer' ), 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase_order' ) );
		add_filter( 'woocommerce_privacy_erase_personal_data_customer', array( $this, 'erase_customer' ), 10, 2 );
	}

	/**
	 * The answers among the meta of an order or a customer.
	 *
	 * @param array<string,mixed> $meta     Meta key => value.
	 * @param array<string,array> $fields   Own fields as set up now: key => [ 'label', … ].
	 * @param array<string,array> $snapshot What the order remembers of its fields: key => [ 'label', 'display', 'value' ].
	 * @param string              $prefix   What stands before the key of a field ('_' on orders).
	 * @return array<string,array{name:string,value:string}> Meta key => label and answer.
	 */
	public static function answers( array $meta, array $fields, array $snapshot, string $prefix ): array {
		$out = array();
		foreach ( $snapshot as $key => $row ) {
			if ( is_array( $row ) ) {
				$out[ $prefix . $key ] = array(
					'name'  => (string) ( $row['label'] ?? $key ),
					'value' => (string) ( $row['display'] ?? $row['value'] ?? '' ),
				);
			}
		}
		foreach ( $meta as $name => $value ) {
			$name = (string) $name;
			$key  = self::field_of( $name );
			if ( '' === $key && 0 === strncmp( $name, $prefix, strlen( $prefix ) ) && isset( $fields[ substr( $name, strlen( $prefix ) ) ] ) ) {
				$key = substr( $name, strlen( $prefix ) );
			}
			if ( '' === $key || isset( $out[ $name ] ) || ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$out[ $name ] = array(
				'name'  => (string) ( $fields[ $key ]['label'] ?? $key ),
				'value' => isset( $fields[ $key ] ) ? FieldConfig::display_value( $fields[ $key ], $value, __( 'Yes', 'paga' ), __( 'No', 'paga' ) ) : (string) $value,
			);
		}
		return array_filter(
			$out,
			static function ( $row ) {
				return '' !== $row['value'];
			}
		);
	}

	/** Key of our field in the name WooCommerce's Checkout block gave it, else ''. */
	private static function field_of( string $name ): string {
		foreach ( self::BLOCK_PREFIXES as $prefix ) {
			$start = $prefix . Module::BLOCK_NS . '/';
			if ( 0 === strpos( $name, $start ) ) {
				return substr( $name, strlen( $start ) );
			}
		}
		return '';
	}

	/** @param \WC_Data $thing Order or customer. */
	private static function meta( $thing ): array {
		$out = array();
		foreach ( $thing->get_meta_data() as $row ) {
			$data                          = $row->get_data();
			$out[ (string) $data['key'] ] = $data['value'];
		}
		return $out;
	}

	private function of_order( \WC_Order $order ): array {
		$snapshot = $order->get_meta( Module::META_SNAP );
		return self::answers( self::meta( $order ), ( $this->fields )(), is_array( $snapshot ) ? $snapshot : array(), '_' );
	}

	private function of_customer( \WC_Customer $customer ): array {
		return self::answers( self::meta( $customer ), ( $this->fields )(), array(), '' );
	}

	/**
	 * @param array     $data  Rows of [name, value].
	 * @param \WC_Order $order Order.
	 */
	public function export_order( $data, $order ) {
		return $order instanceof \WC_Order ? array_merge( (array) $data, array_values( $this->of_order( $order ) ) ) : $data;
	}

	/**
	 * @param array        $data     Rows of [name, value].
	 * @param \WC_Customer $customer Customer.
	 */
	public function export_customer( $data, $customer ) {
		return $customer instanceof \WC_Customer ? array_merge( (array) $data, array_values( $this->of_customer( $customer ) ) ) : $data;
	}

	/** WooCommerce has just removed its own personal data from this order. */
	public function erase_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$keys = array_keys( $this->of_order( $order ) );
		if ( ! $keys ) {
			return;
		}
		foreach ( $keys as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->delete_meta_data( Module::META_SNAP );
		$order->save();
	}

	/**
	 * @param array        $response WordPress's eraser answer.
	 * @param \WC_Customer $customer Customer.
	 */
	public function erase_customer( $response, $customer ) {
		$keys = $customer instanceof \WC_Customer ? array_keys( $this->of_customer( $customer ) ) : array();
		if ( ! $keys || ! is_array( $response ) ) {
			return $response;
		}
		foreach ( $keys as $key ) {
			$customer->delete_meta_data( $key );
		}
		$customer->save();
		$response['items_removed'] = true;
		$response['messages'][]    = __( 'Removed the answers to the shop\'s own checkout fields.', 'paga' );
		return $response;
	}
}
