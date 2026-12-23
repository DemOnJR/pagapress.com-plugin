<?php
/**
 * Affiliates module: cache-proof link + coupon attribution, rule-based commissions, hold period,
 * line-level refund reversal, payouts and a client-rendered affiliate portal.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Modules\AbstractModule;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID = 'affiliates';

	/** @var Services|null */
	private $services;

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Affiliates', 'paga' );
	}

	public function description(): string {
		return __( 'Let others send you customers, with their own link or coupon, and pay them a commission.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function enabled_by_default(): bool {
		return false;
	}

	public function texts(): array {
		return array( 'terms_text' );
	}

	public function defaults(): array {
		return array(
			// Attribution.
			'param'              => 'ref',
			'cookie_days'        => 30,
			'credit'             => 'first',
			'precedence'         => 'coupon',
			'allow_id_refs'      => true,
			'auto_apply_coupon'  => true,
			'consent_mode'       => 'off',
			'consent_category'   => 'marketing',
			// Commissions.
			'rate_type'          => 'percent',
			'rate'               => 10,
			'include_shipping'   => false,
			'include_tax'        => false,
			'category_tie_break' => 'highest',
			'hold_days'          => 30,
			'renewals'           => true,
			'renewal_rate_type'  => 'percent',
			'renewal_rate'       => '',
			// Fraud.
			'self_referral'      => 'flag',
			'visit_rate_limit'   => 30,
			'flag_coupon_only'   => false,
			// Registration.
			'auto_approve'       => false,
			'allow_guest_signup' => true,
			'terms_text'         => __( 'I agree to the affiliate program terms.', 'paga' ),
			'terms_url'          => '',
			'terms_version'      => '1',
			'auto_coupon'        => false,
			'coupon_type'        => 'percent',
			'coupon_amount'      => 10,
			'notify_admin'       => true,
			// Payouts.
			'min_payout'         => 50,
			'credit_prefix'      => 'AFFCREDIT',
			'credit_expiry_days' => 365,
			// Privacy.
			'retention_days'     => 90,
		);
	}

	public function fields(): array {
		$d     = $this->defaults();
		$types = array(
			'percent' => __( 'A percentage of the price', 'paga' ),
			'flat'    => __( 'A fixed amount for each item', 'paga' ),
		);
		$fields = array(
			array( 'type' => 'heading', 'label' => __( 'Commission', 'paga' ), 'help' => sprintf( /* translators: %s: link */ __( 'Different rates for some products or affiliates are set on the <a href="%s">Rules tab</a>.', 'paga' ), esc_url( admin_url( 'admin.php?page=pagapress-affiliates&tab=rules' ) ) ) ),
			array( 'key' => 'rate_type', 'type' => 'select', 'label' => __( 'Commission is', 'paga' ), 'options' => $types, 'default' => $d['rate_type'] ),
			array( 'key' => 'rate', 'type' => 'number', 'label' => __( 'Rate', 'paga' ), 'help' => __( 'The percentage, or the amount for each item.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => $d['rate'] ),
			array( 'key' => 'hold_days', 'type' => 'number', 'label' => __( 'Payable after', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( 'Counted from the day the order is paid, so that a return can still come first.', 'paga' ), 'min' => 0, 'max' => 365, 'default' => $d['hold_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Links', 'paga' ) ),
			array( 'key' => 'param', 'type' => 'text', 'label' => __( 'Word in the link', 'paga' ), 'help' => __( 'With “ref”, links look like yourshop.com/?ref=jane. Letters, numbers, - and _ only.', 'paga' ), 'default' => $d['param'] ),
			array( 'key' => 'cookie_days', 'type' => 'number', 'label' => __( 'A visit counts for', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( 'An order placed this long after the visit is still credited. Kept in a cookie.', 'paga' ), 'min' => 1, 'max' => 365, 'default' => $d['cookie_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Applications', 'paga' ), 'help' => __( 'People apply in My Account → Affiliate, or on any page with [pagapress_affiliate_register].', 'paga' ) ),
			array( 'key' => 'auto_approve', 'type' => 'checkbox', 'label' => __( 'Approve new affiliates automatically', 'paga' ), 'default' => false ),
			array( 'key' => 'allow_guest_signup', 'type' => 'checkbox', 'label' => __( 'Visitors without an account can apply', 'paga' ), 'help' => __( 'A customer account is made for them.', 'paga' ), 'default' => true ),
			array( 'key' => 'notify_admin', 'type' => 'checkbox', 'label' => __( 'Email me about new applications', 'paga' ), 'default' => true ),
			array( 'key' => 'terms_text', 'type' => 'text', 'label' => __( 'Text next to the terms box', 'paga' ), 'default' => $d['terms_text'] ),
			array( 'key' => 'terms_url', 'type' => 'url', 'label' => __( 'Terms page', 'paga' ), 'help' => __( 'The address of your terms page. Optional.', 'paga' ), 'placeholder' => 'https://', 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Terms version', 'paga' ), 'fold' => true ),
			array( 'key' => 'terms_version', 'type' => 'text', 'label' => __( 'Version', 'paga' ), 'help' => __( 'Saved with each application. Change it when you change your terms.', 'paga' ), 'default' => $d['terms_version'] ),

			array( 'type' => 'heading', 'label' => __( 'Payouts', 'paga' ) ),
			array( 'key' => 'min_payout', 'type' => 'number', 'label' => __( 'Pay once an affiliate has at least', 'paga' ), 'help' => __( 'Smaller amounts wait for the next payout. Anything taken back after a refund is subtracted first.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => $d['min_payout'] ),

			array( 'type' => 'heading', 'label' => __( 'A coupon for every affiliate', 'paga' ), 'fold' => true ),
			array( 'key' => 'auto_coupon', 'type' => 'checkbox', 'label' => __( 'Make a coupon for each approved affiliate', 'paga' ), 'help' => __( 'The code is their link name in capitals. An order that uses it is credited to them.', 'paga' ), 'default' => false ),
			array(
				'key'     => 'coupon_type',
				'type'    => 'select',
				'label'   => __( 'The coupon takes off', 'paga' ),
				'options' => array(
					'percent'    => __( 'A percentage', 'paga' ),
					'fixed_cart' => __( 'A fixed amount from the cart', 'paga' ),
				),
				'default' => $d['coupon_type'],
				'when'    => array( 'key' => 'auto_coupon' ),
			),
			array( 'key' => 'coupon_amount', 'type' => 'number', 'label' => __( 'How much it takes off', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => $d['coupon_amount'], 'when' => array( 'key' => 'auto_coupon' ) ),
			array( 'key' => 'auto_apply_coupon', 'type' => 'checkbox', 'label' => __( 'Apply it for visitors who came by the link', 'paga' ), 'help' => __( 'Added once, as soon as their cart has something in it.', 'paga' ), 'default' => $d['auto_apply_coupon'], 'when' => array( 'key' => 'auto_coupon' ) ),

			array( 'type' => 'heading', 'label' => __( 'Who is credited', 'paga' ), 'fold' => true ),
			array(
				'key'     => 'credit',
				'type'    => 'select',
				'label'   => __( 'Two affiliate links', 'paga' ),
				'options' => array(
					'first' => __( 'The first one the shopper used', 'paga' ),
					'last'  => __( 'The last one the shopper used', 'paga' ),
				),
				'default' => $d['credit'],
			),
			array(
				'key'     => 'precedence',
				'type'    => 'select',
				'label'   => __( 'A coupon and a link of two affiliates', 'paga' ),
				'options' => array(
					'coupon' => __( 'The coupon wins', 'paga' ),
					'cookie' => __( 'The link wins', 'paga' ),
				),
				'default' => $d['precedence'],
			),
			array( 'key' => 'allow_id_refs', 'type' => 'checkbox', 'label' => __( 'Links may also use the affiliate’s number', 'paga' ), 'default' => $d['allow_id_refs'] ),

			array( 'type' => 'heading', 'label' => __( 'More about commissions', 'paga' ), 'fold' => true ),
			array( 'key' => 'include_shipping', 'type' => 'checkbox', 'label' => __( 'Pay commission on shipping', 'paga' ), 'default' => false ),
			array( 'key' => 'include_tax', 'type' => 'checkbox', 'label' => __( 'Pay commission on tax', 'paga' ), 'default' => false ),
			array(
				'key'     => 'category_tie_break',
				'type'    => 'select',
				'label'   => __( 'Product in several categories with rates', 'paga' ),
				'help'    => __( 'The most specific category wins. This settles the rest.', 'paga' ),
				'options' => array(
					'highest' => __( 'Use the highest commission', 'paga' ),
					'lowest'  => __( 'Use the lowest commission', 'paga' ),
				),
				'default' => $d['category_tie_break'],
			),
		);

		// Only where subscriptions exist. Left out of the form, saved values are kept as they are.
		if ( self::has_subscriptions() ) {
			$fields = array_merge(
				$fields,
				array(
					array( 'type' => 'heading', 'label' => __( 'Subscription renewals', 'paga' ), 'fold' => true ),
					array( 'key' => 'renewals', 'type' => 'checkbox', 'label' => __( 'Pay commission on renewals', 'paga' ), 'help' => __( 'Goes to the affiliate of the first order.', 'paga' ), 'default' => $d['renewals'] ),
					array( 'key' => 'renewal_rate_type', 'type' => 'select', 'label' => __( 'Renewal commission is', 'paga' ), 'options' => $types, 'default' => $d['renewal_rate_type'], 'when' => array( 'key' => 'renewals' ) ),
					array( 'key' => 'renewal_rate', 'type' => 'number', 'label' => __( 'Renewal rate', 'paga' ), 'help' => __( 'Leave empty to pay renewals like first orders.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => '', 'when' => array( 'key' => 'renewals' ) ),
				)
			);
		}

		return array_merge(
			$fields,
			array(
				array( 'type' => 'heading', 'label' => __( 'Cookie consent', 'paga' ), 'fold' => true ),
				array(
					'key'     => 'consent_mode',
					'type'    => 'select',
					'label'   => __( 'Remember visits', 'paga' ),
					'options' => array(
						'off'     => __( 'For every visitor', 'paga' ),
						'require' => __( 'Only after the visitor accepts cookies', 'paga' ),
					),
					'help'    => __( 'The second choice needs a cookie consent plugin. Coupons work either way.', 'paga' ),
					'default' => $d['consent_mode'],
				),
				array(
					'key'     => 'consent_category',
					'type'    => 'select',
					'label'   => __( 'Kind of cookie to ask for', 'paga' ),
					'options' => array(
						'marketing'            => __( 'Marketing', 'paga' ),
						'statistics'           => __( 'Statistics', 'paga' ),
						'statistics-anonymous' => __( 'Anonymous statistics', 'paga' ),
						'functional'           => __( 'Functional', 'paga' ),
					),
					'default' => $d['consent_category'],
					'when'    => array( 'key' => 'consent_mode', 'value' => 'require' ),
				),

				array( 'type' => 'heading', 'label' => __( 'Against abuse', 'paga' ), 'fold' => true ),
				array(
					'key'     => 'self_referral',
					'type'    => 'select',
					'label'   => __( 'Affiliates buying through their own link', 'paga' ),
					'help'    => __( 'Seen by the customer account, email or address.', 'paga' ),
					'options' => array(
						'flag'   => __( 'Keep the commission for you to check', 'paga' ),
						'reject' => __( 'No commission', 'paga' ),
					),
					'default' => $d['self_referral'],
				),
				array( 'key' => 'visit_rate_limit', 'type' => 'number', 'label' => __( 'Visits counted from one computer each minute', 'paga' ), 'help' => __( '0 means no limit. Robots are never counted.', 'paga' ), 'min' => 0, 'max' => 1000, 'default' => $d['visit_rate_limit'] ),
				array( 'key' => 'flag_coupon_only', 'type' => 'checkbox', 'label' => __( 'Check orders that used a coupon without a visit', 'paga' ), 'help' => __( 'Off by default: coupons are often shared by word of mouth.', 'paga' ), 'default' => false ),

				array( 'type' => 'heading', 'label' => __( 'Store credit', 'paga' ), 'fold' => true ),
				array( 'key' => 'credit_prefix', 'type' => 'text', 'label' => __( 'Store credit codes start with', 'paga' ), 'default' => $d['credit_prefix'] ),
				array( 'key' => 'credit_expiry_days', 'type' => 'number', 'label' => __( 'Store credit lasts', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( '0 means it never expires.', 'paga' ), 'min' => 0, 'max' => 3650, 'default' => $d['credit_expiry_days'] ),

				array( 'type' => 'heading', 'label' => __( 'Privacy', 'paga' ), 'fold' => true ),
				array( 'key' => 'retention_days', 'type' => 'number', 'label' => __( 'Keep single visits for', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( 'IP addresses are only kept scrambled. Older visits become daily totals.', 'paga' ), 'min' => 7, 'max' => 730, 'default' => $d['retention_days'] ),
			)
		);
	}

	/** WooCommerce Subscriptions is active. */
	public static function has_subscriptions(): bool {
		return class_exists( 'WC_Subscriptions' ) || function_exists( 'wcs_order_contains_renewal' );
	}

	public function status(): array {
		if ( ! Settings::module_enabled( self::ID ) ) {
			return array();
		}
		$repo    = $this->services()->repo();
		$oldest  = $repo->oldest_pending();
		$waiting = $repo->count_affiliates( 'pending' );
		$first   = $repo->first_active( get_current_user_id() );
		return self::status_items(
			array(
				'active'  => $repo->count_affiliates( 'active' ),
				'waiting' => $waiting,
				'late'    => '' !== $oldest && time() - (int) strtotime( $oldest . ' UTC' ) > Explain::WAIT_DAYS * DAY_IN_SECONDS,
				'guests'  => (bool) $this->opt( 'allow_guest_signup', true ),
				'blocked' => $this->services()->tracking()->consent_plugin_missing(),
				'test'    => $first ? $this->services()->link_for( $first ) : '',
				'name'    => $first ? $this->services()->affiliate_name( $first ) : '',
			)
		);
	}

	/**
	 * The status lines for these facts. Pure apart from translation and admin_url().
	 *
	 * @param array $f active, waiting (int), late (bool), guests (bool), blocked (bool), test (url), name.
	 */
	public static function status_items( array $f ): array {
		$screen = admin_url( 'admin.php?page=pagapress-affiliates' );
		$active = (int) $f['active'];
		$wait   = (int) $f['waiting'];
		$text   = empty( $f['guests'] ) ? __( 'Customers with an account can apply.', 'paga' ) : __( 'Affiliates can apply.', 'paga' );
		/* translators: %d: number of affiliates */
		$text .= ' ' . sprintf( _n( '%d is active.', '%d are active.', $active, 'paga' ), $active );
		if ( $wait ) {
			/* translators: %d: number of applications */
			$text .= ' ' . sprintf( _n( '%d application is waiting.', '%d applications are waiting.', $wait, 'paga' ), $wait );
		}
		if ( ! empty( $f['late'] ) ) {
			$text .= ' ' . __( 'The oldest one has waited more than a week.', 'paga' );
		}
		$items = array(
			array(
				! empty( $f['late'] ) ? 'warning' : 'on',
				$text,
				$wait ? add_query_arg( array( 'status' => 'pending' ), $screen ) : $screen,
				$wait ? __( 'See applications', 'paga' ) : __( 'See affiliates', 'paga' ),
				! empty( $f['late'] ) ? '' : __( 'Open', 'paga' ),
			),
		);
		if ( ! empty( $f['blocked'] ) ) {
			$items[] = array(
				'warning',
				__( 'Visits are to be remembered only after cookies are accepted, but no consent plugin was found: visits through links are not counted. Coupons still work.', 'paga' ),
				add_query_arg( array( 'tab' => 'settings' ), $screen ),
				__( 'Change cookie consent', 'paga' ),
			);
		}
		if ( '' !== (string) $f['test'] ) {
			$items[] = array(
				'off',
				/* translators: %s: affiliate name */
				sprintf( __( 'Open your shop through the link of %s and see whether the visit is counted.', 'paga' ), (string) $f['name'] ),
				(string) $f['test'],
				__( 'Test my link', 'paga' ),
				__( 'Check', 'paga' ),
			);
		}
		return $items;
	}

	public function tables( string $prefix, string $collate ): array {
		return Schema::tables( $prefix, $collate );
	}

	public function boot(): void {
		$this->services()->boot();
	}

	/** Nightly clean-up while this tool is off (see Jobs). */
	public function clean_up(): void {
		$this->services()->ledger()->daily();
	}

	/**
	 * Also while this tool is off, and in safe mode: what is kept about an affiliate can be exported and erased, and
	 * a commission follows its order. Otherwise a refund made meanwhile would still be paid out.
	 */
	public function boot_stats(): void {
		$this->services()->privacy()->hooks();
		$this->services()->ledger()->order_hooks();
	}

	public function admin_boot(): void {
		$this->services()->admin_boot();
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'       => 'pagapress-affiliates',
				'title'      => __( 'Affiliates', 'paga' ),
				'menu_title' => __( 'Affiliates', 'paga' ),
				'render'     => array( $this->services()->admin(), 'render' ),
			),
		);
	}

	public function services(): Services {
		if ( null === $this->services ) {
			$this->services = new Services( $this );
		}
		return $this->services;
	}

	/** Option accessor for collaborators. */
	public function get( string $key, $default = null ) {
		return $this->opt( $key, $default );
	}
}
