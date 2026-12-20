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
		return __( 'Cart recovery', 'pagapress' );
	}

	public function description(): string {
		return __( 'Captures carts on classic and block checkout, sends a reliable email/SMS sequence with unique coupons, restores the exact cart from a secure link and reports honest recovered revenue against a holdout group.', 'pagapress' );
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
			'popup_title'            => __( 'Save your cart for later?', 'pagapress' ),
			'popup_text'             => __( 'Enter your email and we will keep your cart safe, so you can finish on any device.', 'pagapress' ),
			'popup_button'           => __( 'Save my cart', 'pagapress' ),
			'popup_frequency_days'   => 7,
			// Timing.
			'abandon_minutes'        => 15,
			'lost_days'              => 7,
			'token_days'             => 14,
			'attribution_days'       => 7,
			'recheck_hours'          => 72,
			// Consent.
			'consent_mode'           => 'notice',
			'consent_text'           => __( 'We save your cart and may email you a reminder if you do not finish checkout. You can unsubscribe at any time.', 'pagapress' ),
			'checkbox_text'          => __( 'Save my cart and email me a reminder if I do not finish checkout.', 'pagapress' ),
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
			'button_text'            => __( 'Complete my order', 'pagapress' ),
			'button_color'           => '#1f6feb',
			'passwordless_login'     => false,
			// SMS.
			'sms_enabled'            => false,
			'twilio_sid'             => '',
			'twilio_token'           => '',
			'twilio_from'            => '',
			'sms_consent_text'       => __( 'Text me a reminder about my cart (max. 1 message, reply STOP to opt out).', 'pagapress' ),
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
			// Sequence (edited on PagaPress → Cart recovery → Sequence).
			'sequence'               => Sequence::defaults(),
		);
	}

	public function fields(): array {
		$d = $this->defaults();
		return array(
			array( 'type' => 'heading', 'label' => __( 'Capture', 'pagapress' ), 'help' => sprintf( /* translators: %s: link */ __( 'Carts are tracked server-side from WooCommerce cart hooks, so every add-to-cart button works. Edit emails on the <a href="%s">sequence editor</a>.', 'pagapress' ), esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=sequence' ) ) ) ),
			array( 'key' => 'capture_logged_in', 'type' => 'checkbox', 'label' => __( 'Capture logged-in customers automatically', 'pagapress' ), 'default' => $d['capture_logged_in'] ),
			array( 'key' => 'capture_phone', 'type' => 'checkbox', 'label' => __( 'Capture phone number', 'pagapress' ), 'default' => $d['capture_phone'] ),
			array( 'key' => 'anonymous_carts', 'type' => 'checkbox', 'label' => __( 'Store anonymous carts (no email yet)', 'pagapress' ), 'help' => __( 'Kept with status "anonymous" for a short time, never emailed and never counted in statistics.', 'pagapress' ), 'default' => $d['anonymous_carts'] ),
			array( 'key' => 'anonymous_ttl_hours', 'type' => 'number', 'label' => __( 'Delete anonymous carts after (hours)', 'pagapress' ), 'min' => 1, 'max' => 720, 'default' => $d['anonymous_ttl_hours'] ),
			array( 'key' => 'popup_enabled', 'type' => 'checkbox', 'label' => __( 'Email capture popup', 'pagapress' ), 'help' => __( 'Accessible dialog asking guests with a cart for their email. Never shown to logged-in customers or when the email is already known.', 'pagapress' ), 'default' => $d['popup_enabled'] ),
			array(
				'key'     => 'popup_trigger',
				'type'    => 'select',
				'label'   => __( 'Show popup', 'pagapress' ),
				'options' => array(
					'exit'        => __( 'On exit intent (desktop) / after 30 s idle (mobile)', 'pagapress' ),
					'add_to_cart' => __( 'After adding to cart', 'pagapress' ),
					'both'        => __( 'Both', 'pagapress' ),
				),
				'default' => $d['popup_trigger'],
			),
			array( 'key' => 'popup_title', 'type' => 'text', 'label' => __( 'Popup title', 'pagapress' ), 'default' => $d['popup_title'] ),
			array( 'key' => 'popup_text', 'type' => 'textarea', 'label' => __( 'Popup text', 'pagapress' ), 'default' => $d['popup_text'] ),
			array( 'key' => 'popup_button', 'type' => 'text', 'label' => __( 'Popup button', 'pagapress' ), 'default' => $d['popup_button'] ),
			array( 'key' => 'popup_frequency_days', 'type' => 'number', 'label' => __( 'Show the popup at most once every (days)', 'pagapress' ), 'min' => 0, 'max' => 365, 'default' => $d['popup_frequency_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Timing', 'pagapress' ) ),
			array( 'key' => 'abandon_minutes', 'type' => 'number', 'label' => __( 'Cart is abandoned after (minutes of inactivity)', 'pagapress' ), 'min' => 5, 'max' => 1440, 'default' => $d['abandon_minutes'] ),
			array( 'key' => 'lost_days', 'type' => 'number', 'label' => __( 'Mark lost after the last step (days)', 'pagapress' ), 'min' => 1, 'max' => 90, 'default' => $d['lost_days'] ),
			array( 'key' => 'token_days', 'type' => 'number', 'label' => __( 'Recovery links expire after (days)', 'pagapress' ), 'min' => 1, 'max' => 90, 'default' => $d['token_days'] ),
			array( 'key' => 'attribution_days', 'type' => 'number', 'label' => __( 'Attribution window after a link click (days)', 'pagapress' ), 'help' => __( 'An order is counted as "recovered" only if the shopper clicked a recovery link within this window.', 'pagapress' ), 'min' => 1, 'max' => 60, 'default' => $d['attribution_days'] ),
			array( 'key' => 'recheck_hours', 'type' => 'number', 'label' => __( 'Skip sending if the shopper ordered in the last (hours)', 'pagapress' ), 'help' => __( 'Checked against live orders (any status) right before every message.', 'pagapress' ), 'min' => 1, 'max' => 720, 'default' => $d['recheck_hours'] ),

			array( 'type' => 'heading', 'label' => __( 'Consent', 'pagapress' ) ),
			array(
				'key'     => 'consent_mode',
				'type'    => 'select',
				'label'   => __( 'Consent mode', 'pagapress' ),
				'options' => array(
					'notice'   => __( 'Notice under the email field (default)', 'pagapress' ),
					'checkbox' => __( 'Opt-in checkbox required before tracking (strict EU)', 'pagapress' ),
					'none'     => __( 'None', 'pagapress' ),
				),
				'default' => $d['consent_mode'],
			),
			array( 'key' => 'consent_text', 'type' => 'textarea', 'label' => __( 'Notice text', 'pagapress' ), 'default' => $d['consent_text'] ),
			array( 'key' => 'checkbox_text', 'type' => 'text', 'label' => __( 'Checkbox label', 'pagapress' ), 'default' => $d['checkbox_text'] ),

			array( 'type' => 'heading', 'label' => __( 'Bot & spam shield', 'pagapress' ), 'help' => __( 'Honeypot, user-agent (incl. Google Storebot) and fill-time checks are always on.', 'pagapress' ) ),
			array( 'key' => 'min_fill_seconds', 'type' => 'number', 'label' => __( 'Minimum seconds on page before capture', 'pagapress' ), 'min' => 0, 'max' => 30, 'default' => $d['min_fill_seconds'] ),
			array( 'key' => 'rate_limit', 'type' => 'number', 'label' => __( 'Max captures per IP per 10 minutes', 'pagapress' ), 'help' => __( '0 disables the limit.', 'pagapress' ), 'min' => 0, 'max' => 1000, 'default' => $d['rate_limit'] ),
			array( 'key' => 'block_disposable', 'type' => 'checkbox', 'label' => __( 'Block disposable email domains', 'pagapress' ), 'default' => $d['block_disposable'] ),
			array( 'key' => 'mx_check', 'type' => 'checkbox', 'label' => __( 'Check that the email domain can receive mail (DNS MX, cached)', 'pagapress' ), 'default' => $d['mx_check'] ),
			array( 'key' => 'block_emails', 'type' => 'textarea', 'label' => __( 'Blocked emails', 'pagapress' ), 'help' => __( 'One per line.', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'block_domains', 'type' => 'textarea', 'label' => __( 'Blocked domains', 'pagapress' ), 'help' => __( 'One per line; subdomains are blocked too.', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'block_countries', 'type' => 'text', 'label' => __( 'Blocked countries', 'pagapress' ), 'help' => __( 'ISO codes, comma separated (e.g. RU, CN). Uses billing country or WooCommerce geolocation.', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'extra_disposable', 'type' => 'textarea', 'label' => __( 'Extra disposable domains', 'pagapress' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Who gets reminders', 'pagapress' ) ),
			array( 'key' => 'min_total', 'type' => 'number', 'label' => __( 'Minimum cart total', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'exclude_roles', 'type' => 'roles', 'label' => __( 'Exclude roles', 'pagapress' ), 'default' => array() ),
			array( 'key' => 'exclude_products', 'type' => 'products', 'label' => __( 'Exclude carts containing products', 'pagapress' ), 'default' => array() ),
			array( 'key' => 'exclude_categories', 'type' => 'categories', 'label' => __( 'Exclude carts containing categories', 'pagapress' ), 'default' => array() ),
			array( 'key' => 'include_categories', 'type' => 'categories', 'label' => __( 'Only carts containing categories', 'pagapress' ), 'help' => __( 'Leave empty for all.', 'pagapress' ), 'default' => array() ),
			array( 'key' => 'holdout_percent', 'type' => 'number', 'label' => __( 'Holdout control group (%)', 'pagapress' ), 'help' => __( 'This share of eligible carts receives no messages, so the dashboard can show the true incremental uplift of your reminders. 10% is a good start; 0 disables.', 'pagapress' ), 'min' => 0, 'max' => 50, 'default' => 0 ),

			array( 'type' => 'heading', 'label' => __( 'Coupons', 'pagapress' ), 'help' => __( 'Created only when a step with "coupon" is actually sent: unique, single use, locked to the shopper email, auto-applied by the recovery link and deleted once expired and unused.', 'pagapress' ) ),
			array(
				'key'     => 'coupon_type',
				'type'    => 'select',
				'label'   => __( 'Discount type', 'pagapress' ),
				'options' => array(
					'percent'       => __( 'Percentage', 'pagapress' ),
					'fixed_cart'    => __( 'Fixed cart amount', 'pagapress' ),
					'free_shipping' => __( 'Free shipping only', 'pagapress' ),
				),
				'default' => $d['coupon_type'],
			),
			array( 'key' => 'coupon_amount', 'type' => 'number', 'label' => __( 'Amount', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => $d['coupon_amount'] ),
			array( 'key' => 'coupon_free_shipping', 'type' => 'checkbox', 'label' => __( 'Also grant free shipping', 'pagapress' ), 'default' => false ),
			array( 'key' => 'coupon_expiry_days', 'type' => 'number', 'label' => __( 'Coupon valid for (days)', 'pagapress' ), 'min' => 1, 'max' => 90, 'default' => $d['coupon_expiry_days'] ),
			array( 'key' => 'coupon_min_spend', 'type' => 'number', 'label' => __( 'Minimum spend', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'coupon_individual_use', 'type' => 'checkbox', 'label' => __( 'Individual use only', 'pagapress' ), 'default' => true ),
			array( 'key' => 'coupon_prefix', 'type' => 'text', 'label' => __( 'Code prefix', 'pagapress' ), 'default' => $d['coupon_prefix'] ),
			array( 'key' => 'coupon_per_email_days', 'type' => 'number', 'label' => __( 'One recovery coupon per email every (days)', 'pagapress' ), 'help' => __( 'Stops shoppers from abandoning on purpose to farm coupons. Carts that already use a coupon never get another one.', 'pagapress' ), 'min' => 0, 'max' => 365, 'default' => $d['coupon_per_email_days'] ),

			array( 'type' => 'heading', 'label' => __( 'Emails', 'pagapress' ), 'help' => __( 'Sent with your WooCommerce email template, From name and address (WooCommerce → Settings → Emails).', 'pagapress' ) ),
			array( 'key' => 'button_text', 'type' => 'text', 'label' => __( 'Button text', 'pagapress' ), 'default' => $d['button_text'] ),
			array( 'key' => 'button_color', 'type' => 'color', 'label' => __( 'Button color', 'pagapress' ), 'default' => $d['button_color'] ),
			array( 'key' => 'show_sku', 'type' => 'checkbox', 'label' => __( 'Show SKU in the item table', 'pagapress' ), 'default' => false ),
			array( 'key' => 'show_images', 'type' => 'checkbox', 'label' => __( 'Show product images in the item table', 'pagapress' ), 'default' => true ),
			array( 'key' => 'passwordless_login', 'type' => 'checkbox', 'label' => __( 'Log registered customers in from the recovery link', 'pagapress' ), 'help' => __( 'Off by default. Only for the cart owner\'s own customer account (never staff accounts), first click only.', 'pagapress' ), 'default' => false ),

			array( 'type' => 'heading', 'label' => __( 'SMS (Twilio)', 'pagapress' ), 'help' => __( 'Optional. Shoppers must tick an SMS consent checkbox. Max one SMS per cart, never during quiet hours (store timezone). Enable SMS per step in the sequence editor.', 'pagapress' ) ),
			array( 'key' => 'sms_enabled', 'type' => 'checkbox', 'label' => __( 'Enable SMS reminders', 'pagapress' ), 'default' => false ),
			array( 'key' => 'twilio_sid', 'type' => 'text', 'label' => __( 'Twilio Account SID', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'twilio_token', 'type' => 'secret', 'label' => __( 'Twilio Auth token', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'twilio_from', 'type' => 'text', 'label' => __( 'From number / Messaging Service SID', 'pagapress' ), 'placeholder' => '+15550100000', 'default' => '' ),
			array( 'key' => 'sms_consent_text', 'type' => 'text', 'label' => __( 'SMS consent checkbox label', 'pagapress' ), 'default' => $d['sms_consent_text'] ),
			array( 'key' => 'sms_quiet_start', 'type' => 'number', 'label' => __( 'Quiet hours start (0-23)', 'pagapress' ), 'min' => 0, 'max' => 23, 'default' => 21 ),
			array( 'key' => 'sms_quiet_end', 'type' => 'number', 'label' => __( 'Quiet hours end (0-23)', 'pagapress' ), 'min' => 0, 'max' => 23, 'default' => 9 ),

			array( 'type' => 'heading', 'label' => __( 'Owner alert', 'pagapress' ) ),
			array( 'key' => 'owner_alert', 'type' => 'checkbox', 'label' => __( 'Email me when a high-value cart is abandoned', 'pagapress' ), 'default' => false ),
			array( 'key' => 'owner_alert_threshold', 'type' => 'number', 'label' => __( 'Cart value threshold', 'pagapress' ), 'min' => 0, 'step' => '0.01', 'default' => 200 ),
			array( 'key' => 'owner_alert_email', 'type' => 'email', 'label' => __( 'Alert recipient', 'pagapress' ), 'help' => __( 'Defaults to the site admin email.', 'pagapress' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Webhooks', 'pagapress' ), 'help' => __( 'POST JSON for cart.abandoned, cart.recovered, cart.lost and message.sent (Zapier, Make, n8n, WhatsApp tools). Signed with HMAC-SHA256: header X-PagaPress-Signature = sha256=HMAC(secret, timestamp + "." + body), header X-PagaPress-Timestamp.', 'pagapress' ) ),
			array( 'key' => 'webhook_urls', 'type' => 'textarea', 'label' => __( 'Webhook URLs', 'pagapress' ), 'help' => __( 'One HTTPS URL per line.', 'pagapress' ), 'default' => '' ),
			array( 'key' => 'webhook_secret', 'type' => 'text', 'label' => __( 'Signing secret', 'pagapress' ), 'help' => __( 'Leave empty to generate one automatically (shown on the Health tab).', 'pagapress' ), 'default' => '' ),

			array( 'type' => 'heading', 'label' => __( 'Privacy', 'pagapress' ) ),
			array( 'key' => 'retention_days', 'type' => 'number', 'label' => __( 'Delete cart data after (days)', 'pagapress' ), 'min' => 7, 'max' => 730, 'default' => 90 ),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return Repository::schema( $prefix, $collate );
	}

	public function boot(): void {
		$this->services()->boot();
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
				'title'      => __( 'Cart recovery', 'pagapress' ),
				'menu_title' => __( 'Cart recovery', 'pagapress' ),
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
