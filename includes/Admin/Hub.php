<?php
/**
 * The admin's information architecture: menu groups, the pages in each group and every page's tabs.
 *
 * WordPress menus have one submenu level, so pages are grouped under grey section headings (Checkout, Grow revenue,
 * Operations, Insights & tools) and each page's second level is its tab bar. A tab is either one of a module's own
 * screens (its existing admin page) or a module's settings form, so every tool's settings live on its own page as
 * the last tab.
 *
 * Pure data + pure functions (no WordPress calls) so the structure is unit-tested.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

defined( 'ABSPATH' ) || exit;

final class Hub {

	/** Groups in menu order: id => label ('' = no heading). */
	public static function groups(): array {
		return array(
			'main'       => '',
			'checkout'   => __( 'Checkout', 'paga' ),
			'revenue'    => __( 'Grow revenue', 'paga' ),
			'operations' => __( 'Operations', 'paga' ),
			'tools'      => __( 'Insights & tools', 'paga' ),
		);
	}

	/**
	 * Pages in menu order.
	 *
	 * Tab keys: `key` (unique in the page), `label`, `page` (admin page slug the tab lives on), `args` (query args that
	 * select it; the tab with no args is the page's default), `kind` ('screen' = a module's own admin page,
	 * 'settings' = module settings forms, 'core' = rendered by PagaPress itself), `modules` (module ids it needs).
	 */
	public static function pages(): array {
		return array(
			array(
				'id'          => 'overview',
				'group'       => 'main',
				'slug'        => 'pagapress',
				'title'       => __( 'Overview', 'paga' ),
				'description' => __( 'What Paga adds to your store, and what needs your attention.', 'paga' ),
				'tabs'        => array(
					self::tab( 'overview', __( 'Overview', 'paga' ), 'pagapress', array(), 'core', array() ),
				),
			),
			array(
				'id'          => 'checkout',
				'group'       => 'checkout',
				'slug'        => 'pagapress-checkout',
				'title'       => __( 'Checkout design', 'paga' ),
				'description' => __( 'How your checkout and side cart look, and the words shoppers read.', 'paga' ),
				'tabs'        => array(
					self::tab( 'layout', __( 'Layout & style', 'paga' ), 'pagapress-checkout', array(), 'settings', array( 'checkout' ) ),
					self::tab( 'sidecart', __( 'Side cart', 'paga' ), 'pagapress-checkout', array( 'tab' => 'sidecart' ), 'settings', array( 'sidecart' ) ),
					self::tab( 'texts', __( 'Texts', 'paga' ), 'pagapress-checkout', array( 'tab' => 'texts' ), 'core', array( 'checkout', 'sidecart', 'delivery', 'upsells' ) ),
				),
			),
			array(
				'id'          => 'fields',
				'group'       => 'checkout',
				'slug'        => 'pagapress-fields',
				'title'       => __( 'Fields & address', 'paga' ),
				'description' => __( 'The fields shoppers fill in at checkout, and address autocomplete.', 'paga' ),
				'tabs'        => array(
					self::tab( 'editor', __( 'Field editor', 'paga' ), 'pagapress-fields', array(), 'screen', array( 'fields' ) ),
					self::tab( 'address', __( 'Address autocomplete', 'paga' ), 'pagapress-fields', array( 'tab' => 'address' ), 'settings', array( 'address' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-fields', array( 'tab' => 'settings' ), 'settings', array( 'fields' ) ),
				),
			),
			array(
				'id'          => 'guard',
				'group'       => 'checkout',
				'slug'        => 'pagapress-guard',
				'title'       => __( 'Checkout protection', 'paga' ),
				'description' => __( 'Stops card-testing bots from hammering your checkout with stolen cards.', 'paga' ),
				'tabs'        => array(
					self::tab( 'activity', __( 'Activity', 'paga' ), 'pagapress-guard', array(), 'screen', array( 'guard' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-guard', array( 'tab' => 'settings' ), 'settings', array( 'guard' ) ),
				),
			),
			array(
				'id'          => 'offers',
				'group'       => 'revenue',
				'slug'        => 'pagapress-bumps',
				'title'       => __( 'Offers', 'paga' ),
				'description' => __( 'What you offer shoppers on top of their cart: order bumps and after-purchase offers.', 'paga' ),
				'tabs'        => array(
					self::tab( 'all', __( 'All offers', 'paga' ), 'pagapress-bumps', array(), 'core', array( 'bumps', 'upsells' ) ),
					self::tab( 'bumps', __( 'Order bumps', 'paga' ), 'pagapress-bumps', array( 'tab' => 'bumps' ), 'screen', array( 'bumps' ) ),
					self::tab( 'upsells', __( 'After-purchase offers', 'paga' ), 'pagapress-upsells', array(), 'screen', array( 'upsells' ) ),
					self::tab( 'content', __( 'Thank-you content', 'paga' ), 'pagapress-upsells', array( 'tab' => 'content' ), 'screen', array( 'upsells' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-bumps', array( 'tab' => 'settings' ), 'settings', array( 'bumps', 'upsells' ) ),
				),
			),
			array(
				'id'          => 'promotions',
				'group'       => 'revenue',
				'slug'        => 'pagapress-promotions',
				'title'       => __( 'Promotions', 'paga' ),
				'description' => __( 'Automatic discounts: sales, quantity tiers, buy X get Y, free shipping and gifts.', 'paga' ),
				'tabs'        => array(
					self::tab( 'promotions', __( 'Promotions', 'paga' ), 'pagapress-promotions', array(), 'screen', array( 'promotions' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-promotions', array( 'tab' => 'settings' ), 'settings', array( 'promotions' ) ),
				),
			),
			array(
				'id'          => 'recovery',
				'group'       => 'revenue',
				'slug'        => 'pagapress-recovery',
				'title'       => __( 'Cart recovery', 'paga' ),
				'description' => __( 'Emails shoppers who leave a cart, stops the moment they buy, and shows what it brought back.', 'paga' ),
				'tabs'        => array(
					self::tab( 'overview', __( 'Overview', 'paga' ), 'pagapress-recovery', array(), 'screen', array( 'recovery' ) ),
					self::tab( 'carts', __( 'Carts', 'paga' ), 'pagapress-recovery', array( 'tab' => 'carts' ), 'screen', array( 'recovery' ) ),
					self::tab( 'sequence', __( 'Emails', 'paga' ), 'pagapress-recovery', array( 'tab' => 'sequence' ), 'screen', array( 'recovery' ) ),
					self::tab( 'health', __( 'Health', 'paga' ), 'pagapress-recovery', array( 'tab' => 'health' ), 'screen', array( 'recovery' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-recovery', array( 'tab' => 'settings' ), 'settings', array( 'recovery' ) ),
				),
			),
			array(
				'id'          => 'affiliates',
				'group'       => 'revenue',
				'slug'        => 'pagapress-affiliates',
				'title'       => __( 'Affiliates', 'paga' ),
				'description' => __( 'Partners who send you customers, their commissions and payouts.', 'paga' ),
				'tabs'        => array(
					self::tab( 'affiliates', __( 'Affiliates', 'paga' ), 'pagapress-affiliates', array(), 'screen', array( 'affiliates' ) ),
					self::tab( 'commissions', __( 'Commissions', 'paga' ), 'pagapress-affiliates', array( 'tab' => 'commissions' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'rules', __( 'Rules', 'paga' ), 'pagapress-affiliates', array( 'tab' => 'rules' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'payouts', __( 'Payouts', 'paga' ), 'pagapress-affiliates', array( 'tab' => 'payouts' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'reports', __( 'Reports', 'paga' ), 'pagapress-affiliates', array( 'tab' => 'reports' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-affiliates', array( 'tab' => 'settings' ), 'settings', array( 'affiliates' ) ),
				),
			),
			array(
				'id'          => 'delivery',
				'group'       => 'operations',
				'slug'        => 'pagapress-delivery',
				'title'       => __( 'Delivery & pickup', 'paga' ),
				'description' => __( 'Delivery dates, time slots and pickup scheduling, with the bookings for the days ahead.', 'paga' ),
				'tabs'        => array(
					self::tab( 'schedule', __( 'Schedule', 'paga' ), 'pagapress-delivery', array(), 'screen', array( 'delivery' ) ),
					self::tab( 'editor', __( 'Slots, locations & holidays', 'paga' ), 'pagapress-delivery', array( 'tab' => 'editor' ), 'screen', array( 'delivery' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-delivery', array( 'tab' => 'settings' ), 'settings', array( 'delivery' ) ),
				),
			),
			array(
				'id'          => 'withdrawal',
				'group'       => 'operations',
				'slug'        => 'pagapress-withdrawals',
				'title'       => __( 'Withdrawals', 'paga' ),
				'description' => __( 'Customers in the EU who withdraw from an order, and what is still to do.', 'paga' ),
				'tabs'        => array(
					self::tab( 'requests', __( 'Requests', 'paga' ), 'pagapress-withdrawals', array(), 'screen', array( 'withdrawal' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-withdrawals', array( 'tab' => 'settings' ), 'settings', array( 'withdrawal' ) ),
				),
			),
			array(
				'id'          => 'reports',
				'group'       => 'tools',
				'slug'        => 'pagapress-reports',
				'title'       => __( 'Reports', 'paga' ),
				'description' => __( 'Checkout conversion and the revenue each Paga tool added, measured from real orders.', 'paga' ),
				'tabs'        => array(
					self::tab( 'dashboard', __( 'Dashboard', 'paga' ), 'pagapress-reports', array(), 'core', array( 'analytics' ) ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-reports', array( 'tab' => 'settings' ), 'settings', array( 'analytics' ) ),
				),
			),
			array(
				'id'          => 'modules',
				'group'       => 'tools',
				'slug'        => 'pagapress-modules',
				'title'       => __( 'Modules', 'paga' ),
				'description' => __( 'Turn tools on or off. A tool that is off loads nothing on your store and leaves the menu; its data and settings are kept.', 'paga' ),
				'tabs'        => array(
					self::tab( 'modules', __( 'Modules', 'paga' ), 'pagapress-modules', array(), 'core', array() ),
				),
			),
			array(
				'id'          => 'diagnostics',
				'group'       => 'tools',
				'slug'        => 'pagapress-diagnostics',
				'title'       => __( 'Diagnostics', 'paga' ),
				'description' => __( 'Find conflicts with other plugins, see logs and copy a system report.', 'paga' ),
				'tabs'        => array(
					self::tab( 'diagnostics', __( 'Diagnostics', 'paga' ), 'pagapress-diagnostics', array(), 'screen', array( 'diagnostics' ) ),
					self::tab( 'backup', __( 'Save & load settings', 'paga' ), 'pagapress-diagnostics', array( 'tab' => 'backup' ), 'core', array() ),
					self::tab( 'settings', __( 'Settings', 'paga' ), 'pagapress-diagnostics', array( 'tab' => 'settings' ), 'settings', array( 'diagnostics' ) ),
				),
			),
		);
	}

	private static function tab( string $key, string $label, string $page, array $args, string $kind, array $modules ): array {
		return compact( 'key', 'label', 'page', 'args', 'kind', 'modules' );
	}

	/**
	 * Pages and tabs available with the modules switched on. A screen tab needs all its modules; settings and core
	 * tabs need any of them (core tabs without modules are always there). A page without tabs left is dropped.
	 *
	 * @param string[] $enabled Enabled module ids.
	 */
	public static function visible( array $pages, array $enabled ): array {
		$out = array();
		foreach ( $pages as $page ) {
			$tabs = array();
			foreach ( $page['tabs'] as $tab ) {
				$have = array_intersect( $tab['modules'], $enabled );
				$any  = 'screen' !== $tab['kind'];
				$ok   = ! $tab['modules'] || ( $any ? (bool) $have : count( $have ) === count( $tab['modules'] ) );
				if ( $ok ) {
					$tab['modules'] = $any ? array_values( $have ) : $tab['modules'];
					$tabs[]         = $tab;
				}
			}
			if ( $tabs ) {
				$page['tabs'] = $tabs;
				$out[]        = $page;
			}
		}
		return $out;
	}

	/**
	 * The page and tab a request is on, or null when the admin page is not one of ours.
	 * The tab whose args all match the query wins; with several, the most specific; with none, the page's default.
	 *
	 * @param array  $pages Visible pages.
	 * @param string $slug  Requested admin page slug.
	 * @param array  $get   Query args.
	 * @return array|null ['page' => array, 'tab' => array]
	 */
	public static function locate( array $pages, string $slug, array $get ): ?array {
		$best = null;
		$rank = -1;
		foreach ( $pages as $page ) {
			foreach ( $page['tabs'] as $tab ) {
				if ( $tab['page'] !== $slug ) {
					continue;
				}
				$match = true;
				foreach ( $tab['args'] as $k => $v ) {
					if ( ! isset( $get[ $k ] ) || (string) $get[ $k ] !== (string) $v ) {
						$match = false;
						break;
					}
				}
				if ( $match && count( $tab['args'] ) > $rank ) {
					$best = array(
						'page' => $page,
						'tab'  => $tab,
					);
					$rank = count( $tab['args'] );
				}
			}
		}
		return $best;
	}

	/** Admin page slugs that tabs live on but are not menu entries themselves (e.g. the after-purchase offers list). */
	public static function hidden_slugs( array $pages ): array {
		$menu  = array_column( $pages, 'slug' );
		$extra = array();
		foreach ( $pages as $page ) {
			foreach ( $page['tabs'] as $tab ) {
				if ( ! in_array( $tab['page'], $menu, true ) ) {
					$extra[ $tab['page'] ] = $page['title'];
				}
			}
		}
		return $extra;
	}

	/**
	 * Where a module's settings now live: [page slug, query args], or null when no page holds them.
	 *
	 * @param string $module Module id.
	 */
	public static function settings_location( array $pages, string $module ): ?array {
		foreach ( $pages as $page ) {
			foreach ( $page['tabs'] as $tab ) {
				if ( 'settings' === $tab['kind'] && in_array( $module, $tab['modules'], true ) ) {
					return array( $tab['page'], $tab['args'] );
				}
			}
		}
		return null;
	}
}
