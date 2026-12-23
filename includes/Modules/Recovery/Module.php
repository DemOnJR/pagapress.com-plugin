<?php
/**
 * Cart abandonment recovery module.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID = 'recovery';

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Cart recovery', 'paga' );
	}

	public function description(): string {
		return __( 'Captures carts on classic and block checkout, sends a reliable email/SMS sequence with unique coupons, restores the exact cart from a secure link and reports honest recovered revenue against a holdout group.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function defaults(): array {
		return array(
			// Capture.
			'capture_logged_in'      => true,
			'capture_phone'          => true,
			'anonymous_carts'        => false,
			'anonymous_ttl_hours'    => 48,
			'popup_enabled'          => false,
			'popup_trigger'          => 'exit',
			'popup_title'            => __( 'Save your cart for later?', 'paga' ),
			'popup_text'             => __( 'Enter your email and we will keep your cart safe, so you can finish on any device.', 'paga' ),
			'popup_button'           => __( 'Save my cart', 'paga' ),
			'popup_frequency_days'   => 7,
			// Timing.
			'abandon_minutes'        => 15,
			'lost_days'              => 7,
			'token_days'             => 14,
			'attribution_days'       => 7,
			'recheck_hours'          => 72,
			// Consent.
			'consent_mode'           => 'notice',
			'consent_text'           => __( 'We save your cart and may email you a reminder if you do not finish checkout. You can unsubscribe at any time.', 'paga' ),
			'checkbox_text'          => __( 'Save my cart and email me a reminder if I do not finish checkout.', 'paga' ),
			// Bot shield.
			'min_fill_seconds'       => 2,
			'rate_limit'             => 20,
			'block_disposable'       => true,
			'mx_check'               => false,
			'block_emails'           => '',
			'block_domains'          => '',
			'block_countries'        => '',
			'extra_disposable'       => '',
			// Rules.
			'min_total'              => 0,
			'exclude_roles'          => array(),
			'exclude_products'       => array(),
			'exclude_categories'     => array(),
			'include_categories'     => array(),
			'holdout_percent'        => 0,
			// Coupons.
			'coupon_type'            => 'percent',
			'coupon_amount'          => 10,
			'coupon_free_shipping'   => false,
			'coupon_expiry_days'     => 3,
			'coupon_min_spend'       => 0,
			'coupon_individual_use'  => true,
			'coupon_prefix'          => 'BACK',
			'coupon_per_email_days'  => 30,
			// Emails.
			'show_sku'               => false,
			'show_images'            => true,
			'button_text'            => __( 'Complete my order', 'paga' ),
			'button_color'           => '#1f6feb',
			'passwordless_login'     => false,
			// SMS.
			'sms_enabled'            => false,
			'twilio_sid'             => '',
			'twilio_token'           => '',
			'twilio_from'            => '',
			'sms_consent_text'       => __( 'Text me a reminder about my cart (max. 1 message, reply STOP to opt out).', 'paga' ),
			'sms_quiet_start'        => 21,
			'sms_quiet_end'          => 9,
			// Owner alert.
			'owner_alert'            => false,
			'owner_alert_threshold'  => 200,
			'owner_alert_email'      => '',
			// Webhooks.
			'webhook_urls'           => '',
			'webhook_secret'         => '',
			// Privacy.
			'retention_days'         => 90,
			// Sequence (edited on Paga → Cart recovery → Emails).
			'sequence'               => Sequence::defaults(),
		);
	}

	public function fields(): array {
		$d = $this->defaults();
		return array(
			array( 'type' => 'heading', 'label' => __( 'Capture', 'paga' ), 'help' => sprintf( /* translators: %s: link */ __( 'Carts are tracked server-side from WooCommerce cart hooks, so every add-to-cart button works. Edit emails on the <a href="%s">Emails tab</a>.', 'paga' ), esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=sequence' ) ) ) ),
			array( 'key' => 'capture_logged_in', 'type' => 'checkbox', 'label' => __( 'Capture logged-in customers automatically', 'paga' ), 'default' => $d['capture_logged_in'] ),
			array( 'key' => 'capture_phone', 'type' => 'checkbox', 'label' => __( 'Capture phone number', 'paga' ), 'default' => $d['capture_phone'] ),
			array( 'key' => 'anonymous_carts', 'type' => 'checkbox', 'label' => __( 'Store anonymous carts (no email yet)', 'paga' ), 'help' => __( 'Kept with status "anonymous" for a short time, never emailed and never counted in statistics.', 'paga' ), 'default' => $d['anonymous_carts'] ),
			array( 'key' => 'anonymous_ttl_hours', 'type' => 'number', 'label' => __( 'Delete anonymous carts after (hours)', 'paga' ), 'min' => 1, 'max' => 720, 'default' => $d['anonymous_ttl_hours'] ),
			array( 'key' => 'popup_enabled', 'type' => 'checkbox', 'label' => __( 'Email capture popup', 'paga' ), 'help' => __( 'Accessible dialog asking guests with a cart for their email. Never shown to logged-in customers or when the email is already known.', 'paga' ), 'default' => $d['popup_enabled'] ),
			array(
				'key'     => 'popup_trigger',
				'type'    => 'select',
				'label'   => __( 'Show popup', 'paga' ),
				'options' => array(
					'exit'        => __( 'On exit intent (desktop) / after 30 s idle (mobile)', 'paga' ),
					'add_to_cart' => __( 'After adding to cart', 'paga' ),
					'both'        => __( 'Both', 'paga' ),
				),
				'default' => $d['popup_trigger'],
			),
			array( 'key' => 'popup_title', 'type' => 'text', 'label' => __( 'Popup title', 'paga' ), 'default' => $d['popup_title'] ),
			array( 'key' => 'popup_text', 'type' => 'textarea', 'label' => __( 'Popup text', 'paga' ), 'default' => $d['popup_text'] ),
			array( 'key' => 'popup_button', 'type' => 'text', 'label' => __( 'Popup button', 'paga' ), 'default' => $d['popup_button'] ),
			array( 'key' => 'popup_frequency_days', 'type' => 'number', 'label' => __( 'Show the popup at most once every (days)', 'paga' ), 'min' => 0, 'max' => 365, 'default' => $d['popup_frequency_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Timing', 'paga' ) ),
			array( 'key' => 'abandon_minutes', 'type' => 'number', 'label' => __( 'Cart is abandoned after (minutes of inactivity)', 'paga' ), 'min' => 5, 'max' => 1440, 'default' => $d['abandon_minutes'] ),
			array( 'key' => 'lost_days', 'type' => 'number', 'label' => __( 'Mark lost after the last step (days)', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['lost_days'] ),
			array( 'key' => 'token_days', 'type' => 'number', 'label' => __( 'Recovery links expire after (days)', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['token_days'] ),
			array( 'key' => 'attribution_days', 'type' => 'number', 'label' => __( 'Attribution window after a link click (days)', 'paga' ), 'help' => __( 'An order is counted as "recovered" only if the shopper clicked a recovery link within this window.', 'paga' ), 'min' => 1, 'max' => 60, 'default' => $d['attribution_days'] ),
			array( 'key' => 'recheck_hours', 'type' => 'number', 'label' => __( 'Skip sending if the shopper ordered in the last (hours)', 'paga' ), 'help' => __( 'Checked against live orders (any status) right before every message.', 'paga' ), 'min' => 1, 'max' => 720, 'default' => $d['recheck_hours'] ),

			array( 'type' => 'heading', 'label' => __( 'Consent', 'paga' ) ),
			array(
				'key'     => 'consent_mode',
				'type'    => 'select',
				'label'   => __( 'Consent mode', 'paga' ),
				'options' => array(
					'notice'   => __( 'Notice under the email field (default)', 'paga' ),
					'checkbox' => __( 'Opt-in checkbox required before tracking (strict EU)', 'paga' ),
					'none'     => __( 'None', 'paga' ),
				),
				'default' => $d['consent_mode'],
			),
			array( 'key' => 'consent_text', 'type' => 'textarea', 'label' => __( 'Notice text', 'paga' ), 'default' => $d['consent_text'] ),
			array( 'key' => 'checkbox_text', 'type' => 'text', 'label' => __( 'Checkbox label', 'paga' ), 'default' => $d['checkbox_text'] ),

			array( 'type' => 'heading', 'label' => __( 'Bot & spam shield', 'paga' ), 'help' => __( 'Honeypot, user-agent (incl. Google Storebot) and fill-time checks are always on.', 'paga' ) ),
			array( 'key' => 'min_fill_seconds', 'type' => 'number', 'label' => __( 'Minimum seconds on page before capture', 'paga' ), 'min' => 0, 'max' => 30, 'default' => $d['min_fill_seconds'] ),
			array( 'key' => 'rate_limit', 'type' => 'number', 'label' => __( 'Max captures per IP per 10 minutes', 'paga' ), 'help' => __( '0 disables the limit.', 'paga' ), 'min' => 0, 'max' => 1000, 'default' => $d['rate_limit'] ),
			array( 'key' => 'block_disposable', 'type' => 'checkbox', 'label' => __( 'Block disposable email domains', 'paga' ), 'default' => $d['block_disposable'] ),
			array( 'key' => 'mx_check', 'type' => 'checkbox', 'label' => __( 'Check that the email domain can receive mail (DNS MX, cached)', 'paga' ), 'default' => $d['mx_check'] ),
			array( 'key' => 'block_emails', 'type' => 'textarea', 'label' => __( 'Blocked emails', 'paga' ), 'help' => __( 'One per line.', 'paga' ), 'default' => '' ),
			array( 'key' => 'block_domains', 'type' => 'textarea', 'label' => __( 'Blocked domains', 'paga' ), 'help' => __( 'One per line; subdomains are blocked too.', 'paga' ), 'default' => '' ),
			array( 'key' => 'block_countries', 'type' => 'text', 'label' => __( 'Blocked countries', 'paga' ), 'help' => __( 'ISO codes, comma separated (e.g. RU, CN). Uses billing country or WooCommerce geolocation.', 'paga' ), 'default' => '' ),
			array( 'key' => 'extra_disposable', 'type' => 'textarea', 'label' => __( 'Extra disposable domains', 'paga' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Who gets reminders', 'paga' ) ),
			array( 'key' => 'min_total', 'type' => 'number', 'label' => __( 'Minimum cart total', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'exclude_roles', 'type' => 'roles', 'label' => __( 'Exclude roles', 'paga' ), 'default' => array() ),
			array( 'key' => 'exclude_products', 'type' => 'products', 'label' => __( 'Exclude carts containing products', 'paga' ), 'default' => array() ),
			array( 'key' => 'exclude_categories', 'type' => 'categories', 'label' => __( 'Exclude carts containing categories', 'paga' ), 'default' => array() ),
			array( 'key' => 'include_categories', 'type' => 'categories', 'label' => __( 'Only carts containing categories', 'paga' ), 'help' => __( 'Leave empty for all.', 'paga' ), 'default' => array() ),
			array( 'key' => 'holdout_percent', 'type' => 'number', 'label' => __( 'Holdout control group (%)', 'paga' ), 'help' => __( 'This share of eligible carts receives no messages, so the Overview tab can show the true incremental uplift of your reminders. 10% is a good start; 0 disables.', 'paga' ), 'min' => 0, 'max' => 50, 'default' => 0 ),

			array( 'type' => 'heading', 'label' => __( 'Coupons', 'paga' ), 'help' => __( 'Created only when a step with "coupon" is actually sent: unique, single use, locked to the shopper email, auto-applied by the recovery link and deleted once expired and unused.', 'paga' ) ),
			array(
				'key'     => 'coupon_type',
				'type'    => 'select',
				'label'   => __( 'Discount type', 'paga' ),
				'options' => array(
					'percent'       => __( 'Percentage', 'paga' ),
					'fixed_cart'    => __( 'Fixed cart amount', 'paga' ),
					'free_shipping' => __( 'Free shipping only', 'paga' ),
				),
				'default' => $d['coupon_type'],
			),
			array( 'key' => 'coupon_amount', 'type' => 'number', 'label' => __( 'Amount', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => $d['coupon_amount'] ),
			array( 'key' => 'coupon_free_shipping', 'type' => 'checkbox', 'label' => __( 'Also grant free shipping', 'paga' ), 'default' => false ),
			array( 'key' => 'coupon_expiry_days', 'type' => 'number', 'label' => __( 'Coupon valid for (days)', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['coupon_expiry_days'] ),
			array( 'key' => 'coupon_min_spend', 'type' => 'number', 'label' => __( 'Minimum spend', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'coupon_individual_use', 'type' => 'checkbox', 'label' => __( 'Individual use only', 'paga' ), 'default' => true ),
			array( 'key' => 'coupon_prefix', 'type' => 'text', 'label' => __( 'Code prefix', 'paga' ), 'default' => $d['coupon_prefix'] ),
			array( 'key' => 'coupon_per_email_days', 'type' => 'number', 'label' => __( 'One recovery coupon per email every (days)', 'paga' ), 'help' => __( 'Stops shoppers from abandoning on purpose to farm coupons. Carts that already use a coupon never get another one.', 'paga' ), 'min' => 0, 'max' => 365, 'default' => $d['coupon_per_email_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Emails', 'paga' ), 'help' => __( 'Sent with your WooCommerce email template, From name and address (WooCommerce → Settings → Emails).', 'paga' ) ),
			array( 'key' => 'button_text', 'type' => 'text', 'label' => __( 'Button text', 'paga' ), 'default' => $d['button_text'] ),
			array( 'key' => 'button_color', 'type' => 'color', 'label' => __( 'Button color', 'paga' ), 'default' => $d['button_color'] ),
			array( 'key' => 'show_sku', 'type' => 'checkbox', 'label' => __( 'Show SKU in the item table', 'paga' ), 'default' => false ),
			array( 'key' => 'show_images', 'type' => 'checkbox', 'label' => __( 'Show product images in the item table', 'paga' ), 'default' => true ),
			array( 'key' => 'passwordless_login', 'type' => 'checkbox', 'label' => __( 'Log registered customers in from the recovery link', 'paga' ), 'help' => __( 'Off by default. Only for the cart owner\'s own customer account (never staff accounts), first click only.', 'paga' ), 'default' => false ),

			array( 'type' => 'heading', 'label' => __( 'SMS (Twilio)', 'paga' ), 'help' => __( 'Optional. Shoppers must tick an SMS consent checkbox. Max one SMS per cart, never during quiet hours (store timezone). Turn on SMS for each step on the Emails tab.', 'paga' ) ),
			array( 'key' => 'sms_enabled', 'type' => 'checkbox', 'label' => __( 'Enable SMS reminders', 'paga' ), 'default' => false ),
			array( 'key' => 'twilio_sid', 'type' => 'text', 'label' => __( 'Twilio Account SID', 'paga' ), 'default' => '' ),
			array( 'key' => 'twilio_token', 'type' => 'secret', 'label' => __( 'Twilio Auth token', 'paga' ), 'default' => '' ),
			array( 'key' => 'twilio_from', 'type' => 'text', 'label' => __( 'From number / Messaging Service SID', 'paga' ), 'placeholder' => '+15550100000', 'default' => '' ),
			array( 'key' => 'sms_consent_text', 'type' => 'text', 'label' => __( 'SMS consent checkbox label', 'paga' ), 'default' => $d['sms_consent_text'] ),
			array( 'key' => 'sms_quiet_start', 'type' => 'number', 'label' => __( 'Quiet hours start (0-23)', 'paga' ), 'min' => 0, 'max' => 23, 'default' => 21 ),
			array( 'key' => 'sms_quiet_end', 'type' => 'number', 'label' => __( 'Quiet hours end (0-23)', 'paga' ), 'min' => 0, 'max' => 23, 'default' => 9 ),

			array( 'type' => 'heading', 'label' => __( 'Owner alert', 'paga' ) ),
			array( 'key' => 'owner_alert', 'type' => 'checkbox', 'label' => __( 'Email me when a high-value cart is abandoned', 'paga' ), 'default' => false ),
			array( 'key' => 'owner_alert_threshold', 'type' => 'number', 'label' => __( 'Cart value threshold', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 200 ),
			array( 'key' => 'owner_alert_email', 'type' => 'email', 'label' => __( 'Alert recipient', 'paga' ), 'help' => __( 'Defaults to the site admin email.', 'paga' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Webhooks', 'paga' ), 'help' => __( 'POST JSON for cart.abandoned, cart.recovered, cart.lost and message.sent (Zapier, Make, n8n, WhatsApp tools). Signed with HMAC-SHA256: header X-PagaPress-Signature = sha256=HMAC(secret, timestamp + "." + body), header X-PagaPress-Timestamp.', 'paga' ) ),
			array( 'key' => 'webhook_urls', 'type' => 'textarea', 'label' => __( 'Webhook URLs', 'paga' ), 'help' => __( 'One HTTPS URL per line.', 'paga' ), 'default' => '' ),
			array( 'key' => 'webhook_secret', 'type' => 'text', 'label' => __( 'Signing secret', 'paga' ), 'help' => __( 'Leave empty to generate one automatically (shown on the Health tab).', 'paga' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Privacy', 'paga' ) ),
			array( 'key' => 'retention_days', 'type' => 'number', 'label' => __( 'Delete cart data after (days)', 'paga' ), 'min' => 7, 'max' => 730, 'default' => 90 ),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return Repository::schema( $prefix, $collate );
	}

	public function boot(): void {
		$this->services()->boot();
	}

	public function boot_stats(): void {
		add_action(
			'pagapress_order_stats',
			function ( $order, $counts, $net ) {
				$this->services()->repo()->sync_order( $order->get_id(), (bool) $counts, (float) $net );
			},
			10,
			3
		);
	}

	public function admin_boot(): void {
		$this->services()->admin_boot();
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
	}

	/** Recovery problems for the Overview. */
	public function overview_alerts( $alerts ): array {
		$s    = $this->services();
		$base = admin_url( 'admin.php?page=pagapress-recovery' );
		return array_merge(
			(array) $alerts,
			Admin\Alerts::build(
				array(
					'stale'         => $s->dispatcher()->is_stale(),
					'enabled_steps' => Sequence::enabled_count( $s->steps() ),
					'failed_7d'     => $s->repo()->failed_since( gmdate( 'Y-m-d H:i:s', Services::now() - 7 * DAY_IN_SECONDS ) ),
					'from'          => (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) ),
				),
				array(
					'health'   => add_query_arg( 'tab', 'health', $base ),
					'sequence' => add_query_arg( 'tab', 'sequence', $base ),
				)
			)
		);
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'       => 'pagapress-recovery',
				'title'      => __( 'Cart recovery', 'paga' ),
				'menu_title' => __( 'Cart recovery', 'paga' ),
				'render'     => array( $this->services()->admin_page(), 'render' ),
			),
		);
	}

	/** @var Services|null */
	private $services;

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
