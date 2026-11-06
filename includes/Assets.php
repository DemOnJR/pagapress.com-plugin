<?php
/**
 * Asset helpers. Core JS (assets/js/core/pagapress.js) + localized `pagapressFront` object.
 *
 * Modules enqueue their own files with Assets::script()/style() and add data with Assets::add_front_data().
 * Nothing is enqueued unless a module asks for it on the current page.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** @var array */
	private static $front_data = array();

	/** @var bool */
	private static $core_needed = false;

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_core' ), 5 );
		add_action( 'wp_footer', array( __CLASS__, 'print_data' ), 1 );
	}

	public static function url( string $rel ): string {
		return PAGAPRESS_URL . 'assets/' . ltrim( $rel, '/' );
	}

	public static function version( string $rel ): string {
		$file = PAGAPRESS_DIR . 'assets/' . ltrim( $rel, '/' );
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG && is_readable( $file ) ) ? (string) filemtime( $file ) : PAGAPRESS_VERSION;
	}

	public static function register_core(): void {
		wp_register_script( 'pagapress-core', self::url( 'js/core/pagapress.js' ), array(), self::version( 'js/core/pagapress.js' ), true );
		wp_register_style( 'pagapress-core', self::url( 'css/core/pagapress.css' ), array(), self::version( 'css/core/pagapress.css' ) );
	}

	/**
	 * Enqueue a module script (depends on pagapress-core).
	 *
	 * @param string $handle Handle, e.g. 'pagapress-sidecart'.
	 * @param string $rel    Path under assets/, e.g. 'js/sidecart/sidecart.js'.
	 * @param array  $deps   Extra deps (e.g. 'jquery' when listening to Woo's jQuery events).
	 */
	public static function script( string $handle, string $rel, array $deps = array() ): void {
		self::$core_needed = true;
		wp_enqueue_script( 'pagapress-core' );
		wp_enqueue_script( $handle, self::url( $rel ), array_merge( array( 'pagapress-core' ), $deps ), self::version( $rel ), true );
	}

	public static function style( string $handle, string $rel, array $deps = array() ): void {
		wp_enqueue_style( 'pagapress-core' );
		wp_enqueue_style( $handle, self::url( $rel ), array_merge( array( 'pagapress-core' ), $deps ), self::version( $rel ) );
	}

	/** Add data under pagapressFront.modules[$module]. */
	public static function add_front_data( string $module, array $data ): void {
		self::$front_data[ $module ] = array_merge( self::$front_data[ $module ] ?? array(), $data );
	}

	/** Localize the shared object (before footer scripts print). */
	public static function print_data(): void {
		if ( ! self::$core_needed && ! wp_script_is( 'pagapress-core', 'enqueued' ) ) {
			return;
		}
		$data = array(
			'ajax'     => class_exists( '\WC_AJAX' ) ? \WC_AJAX::get_endpoint( '%%endpoint%%' ) : '',
			'nonce'    => wp_create_nonce( Ajax::NONCE_ACTION ),
			'isBlock'  => Context::is_block_checkout_request(),
			'page'     => Context::page_type(),
			'currency' => array(
				'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
				'code'      => get_woocommerce_currency(),
				'decimals'  => wc_get_price_decimals(),
				'decimal'   => wc_get_price_decimal_separator(),
				'thousand'  => wc_get_price_thousand_separator(),
				'format'    => get_woocommerce_price_format(),
			),
			'i18n'     => array(
				'error'   => __( 'Something went wrong. Please try again.', 'pagapress' ),
				'loading' => __( 'Loading…', 'pagapress' ),
				'close'   => __( 'Close', 'pagapress' ),
			),
			'modules'  => (object) self::$front_data,
		);
		wp_add_inline_script( 'pagapress-core', 'window.pagapressFront = ' . wp_json_encode( apply_filters( 'pagapress_front_data', $data ) ) . ';', 'before' );
	}
}
