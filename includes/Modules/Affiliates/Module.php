<?php
/**
 * Affiliates module: cache-proof link + coupon attribution, rule-based commissions, hold period,
 * line-level refund reversal, payouts and a client-rendered affiliate portal.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID = 'affiliates';

	/** @var Services|null */
	private $services;

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Affiliates', 'pagapress' );
	}

	public function description(): string {
		return __( 'Affiliate program with link and coupon attribution that works with page caching and the Checkout block, product/category/affiliate commission rules, a hold period, proportional refund reversal, payouts (PayPal CSV or store credit) and an affiliate dashboard in My Account.', 'pagapress' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function enabled_by_default(): bool {
		return false;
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
			'terms_text'         => __( 'I agree to the affiliate program terms.', 'pagapress' ),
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
		$d = $this->defaults();
		return array(
			array( 'type' => 'heading', 'label' => __( 'Attribution', 'pagapress' ), 'help' => __( 'Links work with full-page caching: a tiny script (under 2 KB, loaded site-wide only while this module is on) reports ?ref= visits to an uncached endpoint that sets a signed first-party cookie. Pretty /ref/SLUG/ links set the cookie server-side, without JavaScript. Attribution is frozen when the order is created, on both the classic checkout and the Checkout block.', 'pagapress' ) ),
			array( 'key' => 'param', 'type' => 'text', 'label' => __( 'Referral parameter', 'pagapress' ), 'help' => __( 'Links look like https://shop.example/?ref=jane or https://shop.example/ref/jane/. Letters, digits, - and _ only.', 'pagapress' ), 'default' => $d['param'] ),
			array( 'key' => 'cookie_days', 'type' => 'number', 'label' => __( 'Cookie lifetime (days)', 'pagapress' ), 'min' => 1, 'max' => 365, 'default' => $d['cookie_days'] ),
			array(
				'key'     => 'credit',
				'type'    => 'select',
				'label'   => __( 'Credit', 'pagapress' ),
				'options' => array(
					'first' => __( 'First affiliate (a valid cookie is never overwritten)', 'pagapress' ),
					'last'  => __( 'Last affiliate (a newer link replaces the cookie)', 'pagapress' ),
				),
				'default' => $d['credit'],
			),
			array(
				'key'     => 'precedence',
				'type'    => 'select',
				'label'   => __( 'When a coupon and a link disagree', 'pagapress' ),
				'options' => array(
					'coupon' => __( 'The affiliate coupon wins (explicit customer action)', 'pagapress' ),
					'cookie' => __( 'The link cookie wins', 'pagapress' ),
				),
				'default' => $d['precedence'],
			),
			array( 'key' => 'allow_id_refs', 'type' => 'checkbox', 'label' => __( 'Also accept numeric affiliate IDs in links', 'pagapress' ), 'default' => $d['allow_id_refs'] ),
			array( 'key' => 'auto_apply_coupon', 'type' => 'checkbox', 'label' => __( 'Auto-apply the affiliate\'s coupon for visitors who arrived via their link', 'pagapress' ), 'help' => __( 'Only coupons marked "auto-apply" on the affiliate. Applied once, when the cart has items.', 'pagapress' ), 'default' => $d['auto_apply_coupon'] ),
			array(
				'key'     => 'consent_mode',
				'type'    => 'select',
				'label'   => __( 'Cookie consent', 'pagapress' ),
				'options' => array(
					'off'     => __( 'Set the cookie on every referral visit', 'pagapress' ),
					'require' => __( 'Only after consent (WP Consent API / wp_has_consent filter)', 'pagapress' ),
				),
				'help'    => __( 'Without consent no visit is recorded and no cookie is set; coupon attribution keeps working.', 'pagapress' ),
				'default' => $d['consent_mode'],
			),
			array(
				'key'     => 'consent_category',
				'type'    => 'select',
				'label'   => __( 'Consent category', 'pagapress' ),
				'options' => array(
					'marketing'           => __( 'Marketing', 'pagapress' ),
					'statistics'          => __( 'Statistics', 'pagapress' ),
					'statistics-anonymous' => __( 'Anonymous statistics', 'pagapress' ),
					'functional'          => __( 'Functional', 'pagapress' ),
				),
				'default' => $d['consent_category'],
			),

			array( 'type' => 'heading', 'label' => __( 'Commissions', 'pagapress' ), 'help' => sprintf( /* translators: %s: link */ __( 'Calculated per order line on the line subtotal after discounts. More specific rates (affiliate + product, affiliate + category, affiliate, group, product, category) are managed on the <a href="%s">Rules tab</a>; this is the store-wide default.', 'pagapress' ), esc_url( admin_url( 'admin.php?page=pagapress-affiliates&tab=rules' ) ) ) ),
			array(
				'key'     => 'rate_type',
				'type'    => 'select',
				'label'   => __( 'Default commission type', 'pagapress' ),
				'options' => array(
					'percent' => __( 'Percentage of the line', 'pagapress' ),
					'flat'    => __( 'Flat amount per item', 'pagapress' ),
				),
				'default' => $d['rate_type'],
			),
			array( 'key' => 'rate', 'type' => 'number', 'label' => __( 'Default commission rate', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => $d['rate'] ),
			array( 'key' => 'include_shipping', 'type' => 'checkbox', 'label' => __( 'Pay commission on shipping', 'pagapress' ), 'default' => false ),
			array( 'key' => 'include_tax', 'type' => 'checkbox', 'label' => __( 'Pay commission on tax', 'pagapress' ), 'default' => false ),
			array(
				'key'     => 'category_tie_break',
				'type'    => 'select',
				'label'   => __( 'Product in several categories with rates', 'pagapress' ),
				'help'    => __( 'The deepest category always wins, then the rule priority. This decides the remaining ties.', 'pagapress' ),
				'options' => array(
					'highest' => __( 'Use the highest commission', 'pagapress' ),
					'lowest'  => __( 'Use the lowest commission', 'pagapress' ),
				),
				'default' => $d['category_tie_break'],
			),
			array( 'key' => 'hold_days', 'type' => 'number', 'label' => __( 'Hold period (days)', 'pagapress' ), 'help' => __( 'Commissions become payable this many days after the order is paid (match your return policy). Checked hourly. Flagged commissions are never approved automatically.', 'pagapress' ), 'min' => 0, 'max' => 365, 'default' => $d['hold_days'] ),
			array( 'key' => 'renewals', 'type' => 'checkbox', 'label' => __( 'Pay commission on subscription renewals', 'pagapress' ), 'help' => __( 'Requires WooCommerce Subscriptions. Renewals inherit the affiliate of the parent order; subscriptions that started without an affiliate are never credited.', 'pagapress' ), 'default' => $d['renewals'] ),
			array(
				'key'     => 'renewal_rate_type',
				'type'    => 'select',
				'label'   => __( 'Renewal commission type', 'pagapress' ),
				'options' => array(
					'percent' => __( 'Percentage of the line', 'pagapress' ),
					'flat'    => __( 'Flat amount per item', 'pagapress' ),
				),
				'default' => $d['renewal_rate_type'],
			),
			array( 'key' => 'renewal_rate', 'type' => 'text', 'label' => __( 'Renewal commission rate', 'pagapress' ), 'help' => __( 'Leave empty to use the normal rules for renewals too.', 'pagapress' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Fraud protection', 'pagapress' ) ),
			array(
				'key'     => 'self_referral',
				'type'    => 'select',
				'label'   => __( 'Self-referrals', 'pagapress' ),
				'help'    => __( 'Same customer account, billing email or billing address as the affiliate (including the affiliate using their own coupon).', 'pagapress' ),
				'options' => array(
					'flag'   => __( 'Record the commission as flagged for review', 'pagapress' ),
					'reject' => __( 'Do not record a commission', 'pagapress' ),
				),
				'default' => $d['self_referral'],
			),
			array( 'key' => 'visit_rate_limit', 'type' => 'number', 'label' => __( 'Max recorded visits per visitor per minute', 'pagapress' ), 'help' => __( 'Per hashed IP. Bots and crawlers are always ignored. 0 disables the limit.', 'pagapress' ), 'min' => 0, 'max' => 1000, 'default' => $d['visit_rate_limit'] ),
			array( 'key' => 'flag_coupon_only', 'type' => 'checkbox', 'label' => __( 'Flag coupon orders without any referral visit', 'pagapress' ), 'help' => __( 'Coupons are legitimately shared offline, so this is off by default.', 'pagapress' ), 'default' => false ),

			array( 'type' => 'heading', 'label' => __( 'Registration', 'pagapress' ), 'help' => __( 'Affiliates apply from My Account → Affiliate or any page with the [pagapress_affiliate_register] shortcode.', 'pagapress' ) ),
			array( 'key' => 'auto_approve', 'type' => 'checkbox', 'label' => __( 'Approve new affiliates automatically', 'pagapress' ), 'default' => false ),
			array( 'key' => 'allow_guest_signup', 'type' => 'checkbox', 'label' => __( 'Let visitors without an account apply (creates a customer account)', 'pagapress' ), 'default' => true ),
			array( 'key' => 'terms_text', 'type' => 'text', 'label' => __( 'Terms checkbox label', 'pagapress' ), 'default' => $d['terms_text'] ),
			array( 'key' => 'terms_url', 'type' => 'url', 'label' => __( 'Terms page URL', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'terms_version', 'type' => 'text', 'label' => __( 'Terms version', 'pagapress' ), 'help' => __( 'Stored with each application.', 'pagapress' ), 'default' => $d['terms_version'] ),
			array( 'key' => 'auto_coupon', 'type' => 'checkbox', 'label' => __( 'Create a coupon for each approved affiliate', 'pagapress' ), 'help' => __( 'Code = the affiliate slug in capitals. Linked to the affiliate and auto-applied for their visitors.', 'pagapress' ), 'default' => false ),
			array(
				'key'     => 'coupon_type',
				'type'    => 'select',
				'label'   => __( 'Affiliate coupon discount type', 'pagapress' ),
				'options' => array(
					'percent'    => __( 'Percentage', 'pagapress' ),
					'fixed_cart' => __( 'Fixed cart amount', 'pagapress' ),
				),
				'default' => $d['coupon_type'],
			),
			array( 'key' => 'coupon_amount', 'type' => 'number', 'label' => __( 'Affiliate coupon amount', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => $d['coupon_amount'] ),
			array( 'key' => 'notify_admin', 'type' => 'checkbox', 'label' => __( 'Email me about new applications', 'pagapress' ), 'default' => true ),

			array( 'type' => 'heading', 'label' => __( 'Payouts', 'pagapress' ) ),
			array( 'key' => 'min_payout', 'type' => 'number', 'label' => __( 'Minimum payout', 'pagapress' ), 'help' => __( 'Affiliates below this approved balance roll over to the next batch. Clawbacks are netted first.', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => $d['min_payout'] ),
			array( 'key' => 'credit_prefix', 'type' => 'text', 'label' => __( 'Store-credit coupon prefix', 'pagapress' ), 'default' => $d['credit_prefix'] ),
			array( 'key' => 'credit_expiry_days', 'type' => 'number', 'label' => __( 'Store credit valid for (days)', 'pagapress' ), 'help' => __( '0 = never expires.', 'pagapress' ), 'min' => 0, 'max' => 3650, 'default' => $d['credit_expiry_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Privacy', 'pagapress' ) ),
			array( 'key' => 'retention_days', 'type' => 'number', 'label' => __( 'Keep raw visits for (days)', 'pagapress' ), 'help' => __( 'IPs are only stored as keyed hashes. Older visits are rolled up into daily statistics and deleted.', 'pagapress' ), 'min' => 7, 'max' => 730, 'default' => $d['retention_days'] ),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return Schema::tables( $prefix, $collate );
	}

	public function boot(): void {
		$this->services()->boot();
	}

	public function admin_boot(): void {
		$this->services()->admin_boot();
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'       => 'pagapress-affiliates',
				'title'      => __( 'Affiliates', 'pagapress' ),
				'menu_title' => __( 'Affiliates', 'pagapress' ),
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
