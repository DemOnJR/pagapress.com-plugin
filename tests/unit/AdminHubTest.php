<?php
/**
 * Admin information architecture: which pages and tabs show, which tab a URL is on, where settings live.
 */

use PagaPress\Admin\Hub;
use PagaPress\Admin\Overview;

require_once dirname( __DIR__, 2 ) . '/includes/Admin/Hub.php';
require_once dirname( __DIR__, 2 ) . '/includes/Admin/Overview.php';

class AdminHubTest extends PagaPress_TestCase {

	private function all_modules(): array {
		return array( 'checkout', 'sidecart', 'fields', 'address', 'bumps', 'upsells', 'promotions', 'recovery', 'affiliates', 'delivery', 'analytics', 'diagnostics', 'guard', 'withdrawal' );
	}

	private function page( array $pages, string $id ): ?array {
		foreach ( $pages as $p ) {
			if ( $p['id'] === $id ) {
				return $p;
			}
		}
		return null;
	}

	public function test_every_module_settings_has_one_home_and_keys_are_unique(): void {
		$pages = Hub::pages();
		$slugs = array_column( $pages, 'slug' );
		$this->assertSame( count( $slugs ), count( array_unique( $slugs ) ), 'page slugs unique' );
		foreach ( $pages as $p ) {
			$keys = array_column( $p['tabs'], 'key' );
			$this->assertSame( count( $keys ), count( array_unique( $keys ) ), 'tab keys unique in ' . $p['id'] );
			$this->assertTrue( isset( Hub::groups()[ $p['group'] ] ), 'known group for ' . $p['id'] );
		}
		foreach ( $this->all_modules() as $m ) {
			$this->assertTrue( null !== Hub::settings_location( $pages, $m ), 'settings home for ' . $m );
		}
		// Settings tabs come after the tool's own screens on every page.
		foreach ( $pages as $p ) {
			$seen = false;
			foreach ( $p['tabs'] as $t ) {
				$settings = 'settings' === $t['kind'] || 'texts' === $t['key'];
				$seen     = $seen || $settings;
				$this->assertFalse( $seen && ! $settings, 'screen after settings on ' . $p['id'] );
			}
		}
	}

	public function test_visible_drops_tabs_and_pages_of_modules_that_are_off(): void {
		$all = Hub::visible( Hub::pages(), $this->all_modules() );
		$this->assertCount( count( Hub::pages() ), $all );

		$some = Hub::visible( Hub::pages(), array( 'bumps', 'recovery' ) );
		$this->assertTrue( null === $this->page( $some, 'affiliates' ), 'affiliates page gone when off' );
		$this->assertTrue( null !== $this->page( $some, 'overview' ), 'overview always there' );
		$this->assertTrue( null !== $this->page( $some, 'modules' ), 'modules always there' );
		$offers = $this->page( $some, 'offers' );
		$this->assertSame( array( 'all', 'bumps', 'settings' ), array_column( $offers['tabs'], 'key' ), 'upsell tabs gone, shared settings kept' );
		$this->assertSame( array( 'bumps' ), $offers['tabs'][2]['modules'], 'settings tab only lists modules that are on' );
		$this->assertSame( array( 'bumps' ), $offers['tabs'][0]['modules'], 'all-offers tab lists the offer tools that are on' );

		$only_upsells = $this->page( Hub::visible( Hub::pages(), array( 'upsells' ) ), 'offers' );
		$this->assertSame( array( 'all', 'upsells', 'content', 'settings' ), array_column( $only_upsells['tabs'], 'key' ) );
		$this->assertCount( 0, Hub::visible( Hub::pages(), array( 'recovery' ) ) === array() ? array() : array_filter( Hub::visible( Hub::pages(), array( 'recovery' ) ), static function ( $p ) { return 'offers' === $p['id']; } ), 'no offers page without bumps or upsells' );
	}

	public function test_locate_picks_the_most_specific_tab(): void {
		$pages = Hub::visible( Hub::pages(), $this->all_modules() );
		$hit   = Hub::locate( $pages, 'pagapress-recovery', array( 'page' => 'pagapress-recovery' ) );
		$this->assertSame( 'overview', $hit['tab']['key'] );
		$hit = Hub::locate( $pages, 'pagapress-recovery', array( 'page' => 'pagapress-recovery', 'tab' => 'sequence' ) );
		$this->assertSame( 'sequence', $hit['tab']['key'] );
		$hit = Hub::locate( $pages, 'pagapress-recovery', array( 'tab' => 'settings', 'saved' => '1' ) );
		$this->assertSame( 'settings', $hit['tab']['key'] );
		// Detail views keep their tab: a cart detail is part of Carts, a bump edit form part of Order bumps.
		$this->assertSame( 'carts', Hub::locate( $pages, 'pagapress-recovery', array( 'tab' => 'carts', 'cart' => '5' ) )['tab']['key'] );
		$this->assertSame( 'bumps', Hub::locate( $pages, 'pagapress-bumps', array( 'tab' => 'bumps', 'action' => 'edit', 'id' => '3' ) )['tab']['key'] );
		$this->assertSame( 'all', Hub::locate( $pages, 'pagapress-bumps', array() )['tab']['key'] );
		// An unknown tab value falls back to the page default.
		$this->assertSame( 'overview', Hub::locate( $pages, 'pagapress-recovery', array( 'tab' => 'nope' ) )['tab']['key'] );
		// The hidden after-purchase page belongs to Offers.
		$hit = Hub::locate( $pages, 'pagapress-upsells', array( 'tab' => 'content' ) );
		$this->assertSame( 'offers', $hit['page']['id'] );
		$this->assertSame( 'content', $hit['tab']['key'] );
		$this->assertTrue( null === Hub::locate( $pages, 'woocommerce', array() ), 'not ours' );
	}

	public function test_locate_returns_null_when_the_default_tab_is_off(): void {
		$pages = Hub::visible( Hub::pages(), array( 'upsells' ) );
		$this->assertTrue( null === Hub::locate( $pages, 'pagapress-bumps', array( 'tab' => 'bumps' ) ) || 'all' === Hub::locate( $pages, 'pagapress-bumps', array( 'tab' => 'bumps' ) )['tab']['key'], 'bump list gone' );
		$this->assertTrue( null === Hub::locate( Hub::visible( Hub::pages(), array( 'recovery' ) ), 'pagapress-delivery', array() ), 'delivery off: caller redirects' );
		$this->assertSame( 'settings', Hub::locate( $pages, 'pagapress-bumps', array( 'tab' => 'settings' ) )['tab']['key'] );
	}

	public function test_hidden_slugs_and_settings_locations(): void {
		$pages = Hub::pages();
		$this->assertSame( array( 'pagapress-upsells' ), array_keys( Hub::hidden_slugs( $pages ) ) );
		$this->assertSame( array( 'pagapress-checkout', array() ), Hub::settings_location( $pages, 'checkout' ) );
		$this->assertSame( array( 'pagapress-checkout', array( 'tab' => 'sidecart' ) ), Hub::settings_location( $pages, 'sidecart' ) );
		$this->assertSame( array( 'pagapress-bumps', array( 'tab' => 'settings' ) ), Hub::settings_location( $pages, 'upsells' ) );
		$this->assertSame( array( 'pagapress-fields', array( 'tab' => 'address' ) ), Hub::settings_location( $pages, 'address' ) );
		$this->assertTrue( null === Hub::settings_location( $pages, 'unknown' ) );
	}

	public function test_overview_checklist_follows_settings_and_modules(): void {
		$none = Overview::checklist( array(), array(), array() );
		$this->assertCount( 0, $none );

		$steps = Overview::checklist( array(), array( 'checkout', 'recovery', 'bumps', 'sidecart', 'promotions' ), array() );
		$this->assertSame( array( 'checkout', 'recovery', 'bumps', 'rewards', 'promotions' ), array_column( $steps, 0 ) );
		$this->assertSame( array( false, false, false, false, false ), array_column( $steps, 2 ) );

		$done = Overview::checklist(
			array(
				'checkout' => array( 'layout' => 'two-column' ),
				'recovery' => array( 'sequence' => array( array( 'enabled' => true ) ) ),
				'sidecart' => array( 'tier2_amount' => '50' ),
			),
			array( 'checkout', 'recovery', 'bumps', 'sidecart', 'promotions' ),
			array( 'bumps' => 2, 'promotions' => 0 )
		);
		$this->assertSame( array( true, true, true, true, false ), array_column( $done, 2 ) );
	}
}
