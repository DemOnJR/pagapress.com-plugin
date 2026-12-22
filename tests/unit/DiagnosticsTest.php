<?php

use PagaPress\Modules\Diagnostics\ConflictDetector;
use PagaPress\Modules\Diagnostics\ConflictRules;
use PagaPress\Modules\Diagnostics\Logger;
use PagaPress\Modules\Diagnostics\ReportFormatter;
use PagaPress\Modules\Diagnostics\SourceResolver;

class PagaPress_Diag_Test_Target {
	public function handle() {}
	public static function stat() {}
	public function __invoke() {}
}

function pagapress_diag_test_fn() {}

class DiagnosticsTest extends PagaPress_TestCase {

	private function resolver() {
		return new SourceResolver(
			array(
				'plugins'      => 'C:\\www\\wp-content\\plugins',
				'mu_plugins'   => '/var/www/wp-content/mu-plugins',
				'themes'       => array( '/var/www/wp-content/themes' ),
				'abspath'      => '/var/www/',
				'plugin_names' => array( 'wp-rocket' => 'WP Rocket', 'hello' => 'Hello Dolly' ),
				'theme_names'  => array( 'astra' => 'Astra' ),
				'self'         => 'paga',
			)
		);
	}

	public function test_matching_hooks() {
		$all = array( 'init', 'woocommerce_checkout_process', 'woocommerce_review_order_before_payment', 'woocommerce_thankyou', 'woocommerce_cart_calculate_fees', 'woocommerce_checkout_fields', 'woocommerce_cart_loaded', 'woocommerce_thankyou_bacs' );
		$out = SourceResolver::matching_hooks( $all );
		$this->assertSame( array( 'woocommerce_cart_calculate_fees', 'woocommerce_checkout_fields', 'woocommerce_checkout_process', 'woocommerce_review_order_before_payment', 'woocommerce_thankyou' ), $out );
	}

	public function test_resolve_sources() {
		$r = $this->resolver();
		$a = $r->resolve( 'C:/www/wp-content/plugins/wp-rocket/inc/x.php' );
		$this->assertSame( 'plugin', $a['type'] );
		$this->assertSame( 'WP Rocket', $a['name'] );
		$this->assertSame( 'wp-rocket/inc/x.php', $a['rel'] );
		$this->assertSame( 'hello', $r->resolve( 'C:\\www\\wp-content\\plugins\\hello.php' )['slug'] );
		$this->assertSame( 'self', $r->resolve( 'C:/www/wp-content/plugins/paga/includes/Plugin.php' )['type'] );
		$this->assertSame( 'woocommerce', $r->resolve( 'C:/www/wp-content/plugins/woocommerce/includes/a.php' )['type'] );
		$t = $r->resolve( '/var/www/wp-content/themes/astra/functions.php' );
		$this->assertSame( 'theme', $t['type'] );
		$this->assertSame( 'Astra', $t['name'] );
		$this->assertSame( 'mu-plugin', $r->resolve( '/var/www/wp-content/mu-plugins/host.php' )['type'] );
		$this->assertSame( 'core', $r->resolve( '/var/www/wp-includes/class-wp-hook.php' )['type'] );
		$this->assertSame( 'unknown', $r->resolve( '' )['type'] );
	}

	public function test_callback_names_and_reflection() {
		$obj = new PagaPress_Diag_Test_Target();
		$this->assertSame( 'PagaPress_Diag_Test_Target->handle', SourceResolver::callback_name( array( $obj, 'handle' ) ) );
		$this->assertSame( 'PagaPress_Diag_Test_Target::stat', SourceResolver::callback_name( array( 'PagaPress_Diag_Test_Target', 'stat' ) ) );
		$this->assertSame( '{closure}', SourceResolver::callback_name( function () {} ) );
		$this->assertSame( 'PagaPress_Diag_Test_Target->__invoke', SourceResolver::callback_name( $obj ) );
		$this->assertSame( 'pagapress_diag_test_fn', SourceResolver::callback_name( 'pagapress_diag_test_fn' ) );

		$this->assertSame( __FILE__, SourceResolver::reflect( array( $obj, 'handle' ) )['file'] );
		$this->assertSame( __FILE__, SourceResolver::reflect( 'PagaPress_Diag_Test_Target::stat' )['file'] );
		$this->assertSame( __FILE__, SourceResolver::reflect( 'pagapress_diag_test_fn' )['file'] );
		$this->assertSame( __FILE__, SourceResolver::reflect( $obj )['file'] );
		$this->assertSame( '', SourceResolver::reflect( 'strlen' )['file'] );
		$this->assertSame( '', SourceResolver::reflect( 'no_such_fn_xyz' )['file'] );
	}

	private function detector( array $plugins, array $options = array(), array $constants = array(), array $server = array() ) {
		return new ConflictDetector(
			array(
				'plugins'   => $plugins,
				'option'    => function ( $name ) use ( $options ) {
					return $options[ $name ] ?? false;
				},
				'constants' => $constants,
				'server'    => $server,
			)
		);
	}

	private function ids( array $found ) {
		return array_map(
			function ( $r ) {
				return $r['id'];
			},
			$found
		);
	}

	public function test_conflict_rules() {
		$rules = ConflictRules::all();
		$this->assertSame( array(), $this->detector( array( 'woocommerce/woocommerce.php' ) )->detect( $rules ) );

		$ids = $this->ids( $this->detector( array( 'wp-rocket/wp-rocket.php' ), array( 'wp_rocket_settings' => array( 'delay_js' => 1 ) ) )->detect( $rules ) );
		$this->assertContains( 'wp-rocket-js', $ids );

		$ids = $this->ids( $this->detector( array( 'wp-rocket/wp-rocket.php' ), array( 'wp_rocket_settings' => array( 'delay_js' => 0 ) ) )->detect( $rules ) );
		$this->assertNotContains( 'wp-rocket-js', $ids );

		$ids = $this->ids( $this->detector( array( 'litespeed-cache/litespeed-cache.php' ), array( 'litespeed.conf.esi' => '1', 'litespeed.conf.optm-js_defer' => '0' ) )->detect( $rules ) );
		$this->assertContains( 'litespeed-esi', $ids );
		$this->assertNotContains( 'litespeed-js', $ids );

		$ids = $this->ids( $this->detector( array(), array(), array(), array( 'HTTP_CF_RAY' => 'abc' ) )->detect( $rules ) );
		$this->assertSame( array( 'cloudflare-rocket-loader' ), $ids );

		$ids = $this->ids( $this->detector( array(), array(), array( 'WP_CACHE' => true ) )->detect( $rules ) );
		$this->assertSame( array( 'page-cache' ), $ids );

		$found = $this->detector( array( 'fluid-checkout/fluid-checkout.php', 'cartflows/cartflows.php' ) )->detect( $rules );
		$this->assertSame( array( 'checkout-replacer' ), $this->ids( $found ) );
		$this->assertSame( array( 'cartflows', 'fluid-checkout' ), array_values( array_intersect( array( 'cartflows', 'fluid-checkout' ), $found[0]['matched_plugins'] ) ) );

		$ids = $this->ids( $this->detector( array( 'perfmatters/perfmatters.php' ), array( 'perfmatters_options' => array( 'assets' => array( 'delay_js' => '1' ) ) ) )->detect( $rules ) );
		$this->assertContains( 'perfmatters-delay', $ids );
	}

	public function test_dig_and_slug() {
		$this->assertSame( 3, ConflictDetector::dig( array( 'a' => array( 'b' => 3 ) ), 'a.b' ) );
		$this->assertSame( null, ConflictDetector::dig( array( 'a' => 1 ), 'a.b' ) );
		$this->assertSame( 'hello', ConflictDetector::slug( 'hello.php' ) );
		$this->assertSame( 'wp-rocket', ConflictDetector::slug( 'wp-rocket/wp-rocket.php' ) );
	}

	public function test_cache_headers() {
		$this->assertSame( '', ConflictDetector::cache_hit_header( array( 'Content-Type' => 'text/html', 'cf-cache-status' => 'DYNAMIC' ) ) );
		$this->assertContains( 'x-litespeed-cache', ConflictDetector::cache_hit_header( array( 'X-LiteSpeed-Cache' => 'hit' ) ) );
		$this->assertContains( 'age', ConflictDetector::cache_hit_header( array( 'Age' => '120' ) ) );
	}

	public function test_cache_verdict() {
		$v = static function ( $code, $headers, $body ) {
			return ConflictDetector::cache_verdict( $code, $headers, $body, 'pagaAAA', 'pagaBBB' );
		};
		$this->assertSame( array( 'fresh', '' ), $v( 200, array(), '<meta content="pagaBBB">' ) );
		$this->assertSame( array( 'cached', '' ), $v( 200, array(), '<meta content="pagaAAA">' ), 'a cache without headers' );
		$this->assertSame( 'cached', $v( 200, array( 'X-Cache' => 'HIT' ), '<meta content="pagaBBB">' )[0] );
		$this->assertSame( 'cached', $v( 302, array( 'X-Cache' => 'HIT', 'Location' => '/cart/' ), '' )[0] );
		$this->assertSame( array( 'redirect', '/cart/' ), $v( 302, array( 'Location' => '/cart/' ), '' ) );
		$this->assertSame( array( 'error', 'HTTP 403' ), $v( 403, array(), 'pagaBBB' ) );
		$this->assertSame( array( 'cached', '' ), $v( 200, array(), '<meta name="paga-cache-test" content="pagaCCC">' ), 'left by an earlier test' );
		$this->assertSame( array( 'unknown', '' ), $v( 200, array(), 'an older copy' ) );
	}

	public function test_report_formatter_and_tail() {
		$text = ReportFormatter::to_text(
			array(
				'WP' => array( 'Version' => '6.8', 'Multisite' => false, 'Empty' => '', 'List' => array( 'a', 'b' ), 'None' => array() ),
			)
		);
		$this->assertContains( "### WP ###\nVersion: 6.8\nMultisite: No\nEmpty: –\nList:\n  - a\n  - b\nNone: –", $text );
		$this->assertSame( array( 'c', 'd' ), ReportFormatter::tail( "a\nb\n\nc\r\nd\n", 2 ) );
		$this->assertSame( array( 'a' ), ReportFormatter::tail( 'a', 5 ) );
	}

	public function test_logger_respects_setting() {
		// No wc_get_logger in tests and debug_log off: must be a silent no-op.
		Logger::log( 'x' );
		$this->assertFalse( Logger::enabled() );
		update_option( 'pagapress_settings', array( 'diagnostics' => array( 'debug_log' => true ) ) );
		\PagaPress\Settings::flush_cache();
		$this->assertTrue( Logger::enabled() );
		Logger::log( array( 'a' => 1 ), 'bogus' ); // Still no fatal without WooCommerce.
	}
}
