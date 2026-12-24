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
		return __( 'Saves carts that are not finished and emails the shopper a link that brings the cart back.', 'paga' );
	}

	public function block_support(): string {
		return 'full';
	}

	public function texts(): array {
		return array( 'popup_title', 'popup_text', 'popup_button', 'consent_text', 'checkbox_text', 'button_text', 'sms_consent_text', 'pay_subject', 'pay_body' );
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
			// Orders placed but not paid.
			'pay_enabled'            => false,
			'pay_minutes'            => 30,
			'pay_subject'            => __( 'Your payment did not go through', 'paga' ),
			'pay_body'               => __( "Hi {first_name},\n\nWe saved your order {order_number}, but the payment was not completed. You can try again or choose another way to pay. Nothing has to be filled in again.\n\n{pay_button}\n\n{order_items}\n\nNeed help? Just reply to this email.", 'paga' ),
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
		$d       = $this->defaults();
		$heading = static function ( string $label, string $help = '', bool $fold = false ): array {
			return array( 'type' => 'heading', 'label' => $label, 'help' => $help, 'fold' => $fold );
		};
		$when    = static function ( string $key, $value = null ): array {
			return null === $value ? array( 'key' => $key ) : array( 'key' => $key, 'value' => $value );
		};
		$amounts = $when( 'coupon_type', array( 'percent', 'fixed_cart' ) );
		return array(
			$heading( __( 'Which carts are saved', 'paga' ), __( 'A cart is saved as soon as the shopper\'s email address is known.', 'paga' ) ),
			array( 'key' => 'capture_logged_in', 'type' => 'checkbox', 'label' => __( 'Save carts of signed-in customers right away', 'paga' ), 'default' => $d['capture_logged_in'] ),
			array( 'key' => 'capture_phone', 'type' => 'checkbox', 'label' => __( 'Save the phone number too', 'paga' ), 'default' => $d['capture_phone'] ),

			$heading( __( 'Consent', 'paga' ) ),
			array(
				'key'     => 'consent_mode',
				'type'    => 'select',
				'label'   => __( 'What shoppers see at checkout', 'paga' ),
				'help'    => __( 'The notice ends with a "Don\'t save my cart" link.', 'paga' ),
				'options' => array(
					'notice'   => __( 'A notice under the email field', 'paga' ),
					'checkbox' => __( 'A checkbox: nothing is saved until it is ticked (strict EU)', 'paga' ),
					'none'     => __( 'Nothing', 'paga' ),
				),
				'default' => $d['consent_mode'],
			),
			array( 'key' => 'consent_text', 'type' => 'textarea', 'label' => __( 'Notice text', 'paga' ), 'default' => $d['consent_text'], 'when' => $when( 'consent_mode', 'notice' ) ),
			array( 'key' => 'checkbox_text', 'type' => 'text', 'label' => __( 'Checkbox text', 'paga' ), 'default' => $d['checkbox_text'], 'when' => $when( 'consent_mode', 'checkbox' ) ),

			$heading( __( 'Reminders', 'paga' ), sprintf( /* translators: %s: link */ __( 'What the emails say and when they go out is set in the <a href="%s">email sequence</a>.', 'paga' ), esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=sequence' ) ) ) ),
			array( 'key' => 'abandon_minutes', 'type' => 'number', 'label' => __( 'A cart counts as left after', 'paga' ), 'after' => __( 'minutes without activity', 'paga' ), 'min' => 5, 'max' => 1440, 'default' => $d['abandon_minutes'] ),
			array( 'key' => 'min_total', 'type' => 'number', 'label' => __( 'Smallest cart that gets reminders', 'paga' ), 'help' => __( '0 means every cart.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),

			$heading( __( 'When a payment does not go through', 'paga' ), __( 'The card was refused, or the shopper never came back from the payment page. One email brings them to the same order to pay for it.', 'paga' ) ),
			array( 'key' => 'pay_enabled', 'type' => 'checkbox', 'label' => __( 'Email shoppers whose order was not paid', 'paga' ), 'help' => $this->pay_help(), 'default' => false ),
			array( 'key' => 'pay_minutes', 'type' => 'number', 'label' => __( 'Send it after', 'paga' ), 'after' => __( 'minutes', 'paga' ), 'help' => $this->pay_limit(), 'min' => 10, 'max' => 1440, 'default' => $d['pay_minutes'], 'when' => $when( 'pay_enabled' ) ),
			array( 'key' => 'pay_subject', 'type' => 'text', 'label' => __( 'Subject', 'paga' ), 'default' => $d['pay_subject'], 'when' => $when( 'pay_enabled' ) ),
			array( 'key' => 'pay_body', 'type' => 'textarea', 'label' => __( 'Text', 'paga' ), 'help' => __( 'You can use {first_name}, {order_number}, {order_total}, {order_items}, {pay_button}, {pay_link} and {store_name}. A test email can be sent from the Health tab.', 'paga' ), 'default' => $d['pay_body'], 'when' => $when( 'pay_enabled' ) ),

			$heading( __( 'Coupon in the reminders', 'paga' ), __( 'Only emails with the coupon box ticked get one: a single-use code for that shopper, made when the email is sent.', 'paga' ) ),
			array(
				'key'     => 'coupon_type',
				'type'    => 'select',
				'label'   => __( 'Discount', 'paga' ),
				'options' => array(
					'percent'       => __( 'Percentage off', 'paga' ),
					'fixed_cart'    => __( 'Fixed amount off', 'paga' ),
					'free_shipping' => __( 'Free shipping only', 'paga' ),
				),
				'default' => $d['coupon_type'],
			),
			array( 'key' => 'coupon_amount', 'type' => 'number', 'label' => __( 'How much off', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => $d['coupon_amount'], 'when' => $amounts ),
			array( 'key' => 'coupon_free_shipping', 'type' => 'checkbox', 'label' => __( 'Free shipping as well', 'paga' ), 'default' => false, 'when' => $amounts ),
			array( 'key' => 'coupon_expiry_days', 'type' => 'number', 'label' => __( 'Coupon works for', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['coupon_expiry_days'] ),
			array( 'key' => 'coupon_min_spend', 'type' => 'number', 'label' => __( 'Smallest order it works on', 'paga' ), 'help' => __( '0 means any order.', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 0 ),
			array( 'key' => 'coupon_individual_use', 'type' => 'checkbox', 'label' => __( 'Cannot be combined with other coupons', 'paga' ), 'default' => true ),
			array( 'key' => 'coupon_prefix', 'type' => 'text', 'label' => __( 'Codes start with', 'paga' ), 'default' => $d['coupon_prefix'] ),
			array( 'key' => 'coupon_per_email_days', 'type' => 'number', 'label' => __( 'One coupon per shopper every', 'paga' ), 'after' => __( 'days', 'paga' ), 'help' => __( 'Stops shoppers from leaving carts just to collect coupons.', 'paga' ), 'min' => 0, 'max' => 365, 'default' => $d['coupon_per_email_days'] ),

			$heading( __( 'Email look', 'paga' ), __( 'Emails use your WooCommerce email design and sender (WooCommerce → Settings → Emails).', 'paga' ) ),
			array( 'key' => 'button_text', 'type' => 'text', 'label' => __( 'Button text', 'paga' ), 'default' => $d['button_text'] ),
			array( 'key' => 'button_color', 'type' => 'color', 'label' => __( 'Button colour', 'paga' ), 'default' => $d['button_color'] ),
			array( 'key' => 'show_images', 'type' => 'checkbox', 'label' => __( 'Show product pictures', 'paga' ), 'default' => true ),
			array( 'key' => 'show_sku', 'type' => 'checkbox', 'label' => __( 'Show product codes (SKU)', 'paga' ), 'default' => false ),

			$heading( __( 'Email popup', 'paga' ), __( 'A small window that asks visitors with a cart for their email.', 'paga' ), true ),
			array( 'key' => 'popup_enabled', 'type' => 'checkbox', 'label' => __( 'Show the popup', 'paga' ), 'help' => __( 'Not shown to signed-in customers or when the email is already known.', 'paga' ), 'default' => $d['popup_enabled'] ),
			array(
				'key'     => 'popup_trigger',
				'type'    => 'select',
				'label'   => __( 'When', 'paga' ),
				'options' => array(
					'exit'        => __( 'When the visitor is about to leave (on phones: after 30 seconds without a tap)', 'paga' ),
					'add_to_cart' => __( 'After adding a product to the cart', 'paga' ),
					'both'        => __( 'Both', 'paga' ),
				),
				'default' => $d['popup_trigger'],
				'when'    => $when( 'popup_enabled' ),
			),
			array( 'key' => 'popup_title', 'type' => 'text', 'label' => __( 'Heading', 'paga' ), 'default' => $d['popup_title'], 'when' => $when( 'popup_enabled' ) ),
			array( 'key' => 'popup_text', 'type' => 'textarea', 'label' => __( 'Text', 'paga' ), 'default' => $d['popup_text'], 'when' => $when( 'popup_enabled' ) ),
			array( 'key' => 'popup_button', 'type' => 'text', 'label' => __( 'Button text', 'paga' ), 'default' => $d['popup_button'], 'when' => $when( 'popup_enabled' ) ),
			array( 'key' => 'popup_frequency_days', 'type' => 'number', 'label' => __( 'Show it to the same visitor at most every', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 0, 'max' => 365, 'default' => $d['popup_frequency_days'], 'when' => $when( 'popup_enabled' ) ),

			$heading( __( 'Text messages (Twilio)', 'paga' ), __( 'Shoppers must tick a box first. One message per cart at most.', 'paga' ), true ),
			array( 'key' => 'sms_enabled', 'type' => 'checkbox', 'label' => __( 'Send text messages too', 'paga' ), 'help' => __( 'Tick "Also send a text message" on the emails in the sequence.', 'paga' ), 'default' => false ),
			array( 'key' => 'twilio_sid', 'type' => 'text', 'label' => __( 'Twilio Account SID', 'paga' ), 'default' => '', 'when' => $when( 'sms_enabled' ) ),
			array( 'key' => 'twilio_token', 'type' => 'secret', 'label' => __( 'Twilio Auth token', 'paga' ), 'default' => '', 'when' => $when( 'sms_enabled' ) ),
			array( 'key' => 'twilio_from', 'type' => 'text', 'label' => __( 'Sender number or Messaging Service SID', 'paga' ), 'placeholder' => '+15550100000', 'help' => sprintf( /* translators: %s: web address */ __( 'Who answers STOP gets no more texts. To let your shop know at once, open your number in Twilio and paste this address under "A message comes in": %s', 'paga' ), '<code>' . esc_html( SmsReplies::url() ) . '</code>' ), 'default' => '', 'when' => $when( 'sms_enabled' ) ),
			array( 'key' => 'sms_consent_text', 'type' => 'text', 'label' => __( 'Checkbox text at checkout', 'paga' ), 'default' => $d['sms_consent_text'], 'when' => $when( 'sms_enabled' ) ),
			array( 'key' => 'sms_quiet_start', 'type' => 'number', 'label' => __( 'No messages from (hour, 0-23)', 'paga' ), 'min' => 0, 'max' => 23, 'default' => 21, 'when' => $when( 'sms_enabled' ) ),
			array( 'key' => 'sms_quiet_end', 'type' => 'number', 'label' => __( 'Until (hour, 0-23)', 'paga' ), 'min' => 0, 'max' => 23, 'default' => 9, 'when' => $when( 'sms_enabled' ) ),

			$heading( __( 'Tell me about big carts', 'paga' ), '', true ),
			array( 'key' => 'owner_alert', 'type' => 'checkbox', 'label' => __( 'Email me when a big cart is left', 'paga' ), 'default' => false ),
			array( 'key' => 'owner_alert_threshold', 'type' => 'number', 'label' => __( 'A big cart is worth at least', 'paga' ), 'min' => 0, 'step' => '0.01', 'default' => 200, 'when' => $when( 'owner_alert' ) ),
			array( 'key' => 'owner_alert_email', 'type' => 'email', 'label' => __( 'Send it to', 'paga' ), 'help' => __( 'Empty means the site\'s admin email.', 'paga' ), 'default' => '', 'when' => $when( 'owner_alert' ) ),

			$heading( __( 'Who gets no reminders', 'paga' ), '', true ),
			array( 'key' => 'exclude_roles', 'type' => 'roles', 'label' => __( 'Customers with these roles', 'paga' ), 'default' => array() ),
			array( 'key' => 'exclude_products', 'type' => 'products', 'label' => __( 'Carts with these products', 'paga' ), 'default' => array() ),
			array( 'key' => 'exclude_categories', 'type' => 'categories', 'label' => __( 'Carts with products from these categories', 'paga' ), 'default' => array() ),
			array( 'key' => 'include_categories', 'type' => 'categories', 'label' => __( 'Remind only carts from these categories', 'paga' ), 'help' => __( 'Leave empty for all.', 'paga' ), 'default' => array() ),
			array( 'key' => 'holdout_percent', 'type' => 'number', 'label' => __( 'Control group', 'paga' ), 'after' => '%', 'help' => __( 'Do not remind this share of carts, to measure what reminders bring. 0 turns it off.', 'paga' ), 'min' => 0, 'max' => 50, 'default' => 0 ),

			$heading( __( 'Spam protection', 'paga' ), __( 'Hidden checks against bots are always on.', 'paga' ), true ),
			array( 'key' => 'min_fill_seconds', 'type' => 'number', 'label' => __( 'Save nothing typed faster than', 'paga' ), 'after' => __( 'seconds after the page opens', 'paga' ), 'min' => 0, 'max' => 30, 'default' => $d['min_fill_seconds'] ),
			array( 'key' => 'rate_limit', 'type' => 'number', 'label' => __( 'Saves allowed from one address in 10 minutes', 'paga' ), 'help' => __( '0 means no limit.', 'paga' ), 'min' => 0, 'max' => 1000, 'default' => $d['rate_limit'] ),
			array( 'key' => 'block_disposable', 'type' => 'checkbox', 'label' => __( 'Refuse throw-away email addresses', 'paga' ), 'default' => $d['block_disposable'] ),
			array( 'key' => 'extra_disposable', 'type' => 'textarea', 'label' => __( 'More throw-away domains', 'paga' ), 'help' => __( 'One per line.', 'paga' ), 'default' => '', 'when' => $when( 'block_disposable' ) ),
			array( 'key' => 'mx_check', 'type' => 'checkbox', 'label' => __( 'Check that the email domain can receive mail', 'paga' ), 'default' => $d['mx_check'] ),
			array( 'key' => 'block_emails', 'type' => 'textarea', 'label' => __( 'Blocked email addresses', 'paga' ), 'help' => __( 'One per line.', 'paga' ), 'default' => '' ),
			array( 'key' => 'block_domains', 'type' => 'textarea', 'label' => __( 'Blocked email domains', 'paga' ), 'help' => __( 'One per line; subdomains are blocked too.', 'paga' ), 'default' => '' ),
			array( 'key' => 'block_countries', 'type' => 'text', 'label' => __( 'Blocked countries', 'paga' ), 'help' => __( 'Two-letter codes with commas, for example: RU, CN.', 'paga' ), 'default' => '' ),

			$heading( __( 'Timing details', 'paga' ), '', true ),
			array( 'key' => 'lost_days', 'type' => 'number', 'label' => __( 'Give up on a cart after the last email', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['lost_days'] ),
			array( 'key' => 'token_days', 'type' => 'number', 'label' => __( 'Links to a cart work for', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 1, 'max' => 90, 'default' => $d['token_days'] ),
			array( 'key' => 'passwordless_login', 'type' => 'checkbox', 'label' => __( 'Sign registered customers in from the emailed link', 'paga' ), 'help' => __( 'Only the cart\'s own customer account, never staff, first click only.', 'paga' ), 'default' => false ),
			array( 'key' => 'attribution_days', 'type' => 'number', 'label' => __( 'Count an order as recovered within', 'paga' ), 'after' => __( 'days of clicking a link', 'paga' ), 'min' => 1, 'max' => 60, 'default' => $d['attribution_days'] ),
			array( 'key' => 'recheck_hours', 'type' => 'number', 'label' => __( 'Send nothing to shoppers who ordered in the last', 'paga' ), 'after' => __( 'hours', 'paga' ), 'min' => 1, 'max' => 720, 'default' => $d['recheck_hours'] ),
			array( 'key' => 'retention_days', 'type' => 'number', 'label' => __( 'Delete saved carts after', 'paga' ), 'after' => __( 'days', 'paga' ), 'min' => 7, 'max' => 730, 'default' => 90 ),

			$heading( __( 'Carts without an email', 'paga' ), '', true ),
			array( 'key' => 'anonymous_carts', 'type' => 'checkbox', 'label' => __( 'Also save carts with no email yet', 'paga' ), 'help' => __( 'Listed for a short time, never emailed and not counted in statistics.', 'paga' ), 'default' => $d['anonymous_carts'] ),
			array( 'key' => 'anonymous_ttl_hours', 'type' => 'number', 'label' => __( 'Delete them after', 'paga' ), 'after' => __( 'hours', 'paga' ), 'min' => 1, 'max' => 720, 'default' => $d['anonymous_ttl_hours'], 'when' => $when( 'anonymous_carts' ) ),

			$heading( __( 'Connect other tools (webhooks)', 'paga' ), __( 'Tells Zapier, Make, n8n or your own tool when a cart is left, recovered or lost, or a message is sent.', 'paga' ), true ),
			array( 'key' => 'webhook_urls', 'type' => 'textarea', 'label' => __( 'Send to these addresses', 'paga' ), 'help' => __( 'One HTTPS address per line.', 'paga' ), 'default' => '' ),
			array( 'key' => 'webhook_secret', 'type' => 'text', 'label' => __( 'Signing secret', 'paga' ), 'help' => __( 'Leave empty to have one made for you (shown in Health).', 'paga' ), 'default' => '' ),
		);
	}

	/** When nothing is sent, and WooCommerce's own notice when the shop has it. */
	private function pay_help(): string {
		$text = __( 'Not sent when they have paid or ordered again in the meantime, or when a product is sold out.', 'paga' );
		$own  = (array) get_option( 'woocommerce_customer_failed_order_settings', array() );
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.5', '>=' ) && 'no' !== ( $own['enabled'] ?? 'yes' ) ) {
			/* translators: %s: link to WooCommerce's settings of that email */
			$text .= ' ' . sprintf( __( 'WooCommerce sends its own "Failed order" notice right away, without a link to pay. You can switch that off <a href="%s">in its email settings</a>.', 'paga' ), esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=wc_email_customer_failed_order' ) ) );
		}
		return $text;
	}

	private function pay_limit(): string {
		$minutes = Payments::cancelled_after();
		/* translators: %d: minutes */
		return $minutes ? sprintf( __( 'WooCommerce cancels unpaid orders after %d minutes ("Hold stock"), so choose less than that.', 'paga' ), $minutes ) : '';
	}

	public function status(): array {
		$s     = $this->services();
		$steps = $s->steps();
		$first = Sequence::next_enabled( $steps, 1 );
		$last  = $s->repo()->latest_message( Services::gmt( Services::now() - 30 * DAY_IN_SECONDS ) );
		$base  = admin_url( 'admin.php?page=pagapress-recovery' );
		return Progress::status_items(
			array(
				'enabled'       => Sequence::enabled_count( $steps ),
				'stale'         => $s->dispatcher()->is_stale(),
				'failed'        => $last && 'failed' === $last['status'],
				'first_minutes' => $first ? max( 5, (int) $this->opt( 'abandon_minutes', 15 ) ) + (int) $steps[ $first ]['delay_minutes'] : 0,
			),
			array(
				'health'   => add_query_arg( 'tab', 'health', $base ),
				'sequence' => add_query_arg( 'tab', 'sequence', $base ),
			)
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return Repository::schema( $prefix, $collate );
	}

	public function boot(): void {
		$this->services()->boot();
	}

	/** Nightly clean-up while this tool is off (see Jobs). */
	public function clean_up(): void {
		$this->services()->dispatcher()->daily();
	}

	public function boot_stats(): void {
		// Saved carts can be exported and erased while this tool is off, too.
		$this->services()->privacy()->hooks();
		// So do the unsubscribe links in emails that were sent before.
		$this->services()->link()->unsubscribe_hooks();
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
