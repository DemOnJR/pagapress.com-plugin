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
			'checkout'   => __( 'Checkout', 'pagapress' ),
			'revenue'    => __( 'Grow revenue', 'pagapress' ),
			'operations' => __( 'Operations', 'pagapress' ),
			'tools'      => __( 'Insights & tools', 'pagapress' ),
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
				'title'       => __( 'Overview', 'pagapress' ),
				'description' => __( 'What PagaPress adds to your store, and what needs your attention.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'overview', __( 'Overview', 'pagapress' ), 'pagapress', array(), 'core', array() ),
				),
			),
			array(
				'id'          => 'checkout',
				'group'       => 'checkout',
				'slug'        => 'pagapress-checkout',
				'title'       => __( 'Checkout design', 'pagapress' ),
				'description' => __( 'How your checkout, side cart and thank-you page look and behave.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'layout', __( 'Layout & style', 'pagapress' ), 'pagapress-checkout', array(), 'settings', array( 'checkout' ) ),
					self::tab( 'sidecart', __( 'Side cart', 'pagapress' ), 'pagapress-checkout', array( 'tab' => 'sidecart' ), 'settings', array( 'sidecart' ) ),
				),
			),
			array(
				'id'          => 'fields',
				'group'       => 'checkout',
				'slug'        => 'pagapress-fields',
				'title'       => __( 'Fields & address', 'pagapress' ),
				'description' => __( 'The fields shoppers fill in at checkout, and address autocomplete.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'editor', __( 'Field editor', 'pagapress' ), 'pagapress-fields', array(), 'screen', array( 'fields' ) ),
					self::tab( 'address', __( 'Address autocomplete', 'pagapress' ), 'pagapress-fields', array( 'tab' => 'address' ), 'settings', array( 'address' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-fields', array( 'tab' => 'settings' ), 'settings', array( 'fields' ) ),
				),
			),
			array(
				'id'          => 'guard',
				'group'       => 'checkout',
				'slug'        => 'pagapress-guard',
				'title'       => __( 'Checkout protection', 'pagapress' ),
				'description' => __( 'Stops card-testing bots from hammering your checkout with stolen cards.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'activity', __( 'Activity', 'pagapress' ), 'pagapress-guard', array(), 'screen', array( 'guard' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-guard', array( 'tab' => 'settings' ), 'settings', array( 'guard' ) ),
				),
			),
			array(
				'id'          => 'offers',
				'group'       => 'revenue',
				'slug'        => 'pagapress-bumps',
				'title'       => __( 'Offers', 'pagapress' ),
				'description' => __( 'What you offer shoppers on top of their cart: order bumps and after-purchase offers.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'all', __( 'All offers', 'pagapress' ), 'pagapress-bumps', array(), 'core', array( 'bumps', 'upsells' ) ),
					self::tab( 'bumps', __( 'Order bumps', 'pagapress' ), 'pagapress-bumps', array( 'tab' => 'bumps' ), 'screen', array( 'bumps' ) ),
					self::tab( 'upsells', __( 'After-purchase offers', 'pagapress' ), 'pagapress-upsells', array(), 'screen', array( 'upsells' ) ),
					self::tab( 'content', __( 'Thank-you content', 'pagapress' ), 'pagapress-upsells', array( 'tab' => 'content' ), 'screen', array( 'upsells' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-bumps', array( 'tab' => 'settings' ), 'settings', array( 'bumps', 'upsells' ) ),
				),
			),
			array(
				'id'          => 'promotions',
				'group'       => 'revenue',
				'slug'        => 'pagapress-promotions',
				'title'       => __( 'Discounts', 'pagapress' ),
				'description' => __( 'Automatic discounts: sales, quantity tiers, buy X get Y, free shipping and gifts.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'promotions', __( 'Promotions', 'pagapress' ), 'pagapress-promotions', array(), 'screen', array( 'promotions' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-promotions', array( 'tab' => 'settings' ), 'settings', array( 'promotions' ) ),
				),
			),
			array(
				'id'          => 'recovery',
				'group'       => 'revenue',
				'slug'        => 'pagapress-recovery',
				'title'       => __( 'Cart recovery', 'pagapress' ),
				'description' => __( 'Emails shoppers who leave a cart, stops the moment they buy, and shows what it brought back.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'overview', __( 'Overview', 'pagapress' ), 'pagapress-recovery', array(), 'screen', array( 'recovery' ) ),
					self::tab( 'carts', __( 'Carts', 'pagapress' ), 'pagapress-recovery', array( 'tab' => 'carts' ), 'screen', array( 'recovery' ) ),
					self::tab( 'sequence', __( 'Emails', 'pagapress' ), 'pagapress-recovery', array( 'tab' => 'sequence' ), 'screen', array( 'recovery' ) ),
					self::tab( 'health', __( 'Health', 'pagapress' ), 'pagapress-recovery', array( 'tab' => 'health' ), 'screen', array( 'recovery' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-recovery', array( 'tab' => 'settings' ), 'settings', array( 'recovery' ) ),
				),
			),
			array(
				'id'          => 'affiliates',
				'group'       => 'revenue',
				'slug'        => 'pagapress-affiliates',
				'title'       => __( 'Affiliates', 'pagapress' ),
				'description' => __( 'Partners who send you customers, their commissions and payouts.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'affiliates', __( 'Affiliates', 'pagapress' ), 'pagapress-affiliates', array(), 'screen', array( 'affiliates' ) ),
					self::tab( 'commissions', __( 'Commissions', 'pagapress' ), 'pagapress-affiliates', array( 'tab' => 'commissions' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'rules', __( 'Rules', 'pagapress' ), 'pagapress-affiliates', array( 'tab' => 'rules' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'payouts', __( 'Payouts', 'pagapress' ), 'pagapress-affiliates', array( 'tab' => 'payouts' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'reports', __( 'Reports', 'pagapress' ), 'pagapress-affiliates', array( 'tab' => 'reports' ), 'screen', array( 'affiliates' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-affiliates', array( 'tab' => 'settings' ), 'settings', array( 'affiliates' ) ),
				),
			),
			array(
				'id'          => 'delivery',
				'group'       => 'operations',
				'slug'        => 'pagapress-delivery',
				'title'       => __( 'Delivery & pickup', 'pagapress' ),
				'description' => __( 'Delivery dates, time slots and pickup scheduling, with the bookings for the days ahead.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'schedule', __( 'Schedule', 'pagapress' ), 'pagapress-delivery', array(), 'screen', array( 'delivery' ) ),
					self::tab( 'editor', __( 'Slots, locations & holidays', 'pagapress' ), 'pagapress-delivery', array( 'tab' => 'editor' ), 'screen', array( 'delivery' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-delivery', array( 'tab' => 'settings' ), 'settings', array( 'delivery' ) ),
				),
			),
			array(
				'id'          => 'reports',
				'group'       => 'tools',
				'slug'        => 'pagapress-reports',
				'title'       => __( 'Reports', 'pagapress' ),
				'description' => __( 'Checkout conversion and the revenue each PagaPress tool added, measured from real orders.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'dashboard', __( 'Dashboard', 'pagapress' ), 'pagapress-reports', array(), 'core', array( 'analytics' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-reports', array( 'tab' => 'settings' ), 'settings', array( 'analytics' ) ),
				),
			),
			array(
				'id'          => 'modules',
				'group'       => 'tools',
				'slug'        => 'pagapress-modules',
				'title'       => __( 'Modules', 'pagapress' ),
				'description' => __( 'Turn tools on or off. A tool that is off loads nothing on your store and leaves the menu; its data and settings are kept.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'modules', __( 'Modules', 'pagapress' ), 'pagapress-modules', array(), 'core', array() ),
				),
			),
			array(
				'id'          => 'diagnostics',
				'group'       => 'tools',
				'slug'        => 'pagapress-diagnostics',
				'title'       => __( 'Diagnostics', 'pagapress' ),
				'description' => __( 'Find conflicts with other plugins, see logs and copy a system report.', 'pagapress' ),
				'tabs'        => array(
					self::tab( 'diagnostics', __( 'Diagnostics', 'pagapress' ), 'pagapress-diagnostics', array(), 'screen', array( 'diagnostics' ) ),
					self::tab( 'settings', __( 'Settings', 'pagapress' ), 'pagapress-diagnostics', array( 'tab' => 'settings' ), 'settings', array( 'diagnostics' ) ),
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
