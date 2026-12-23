<?php

use PagaPress\Choices;
use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\Limits;
use PagaPress\Modules\Promotions\CatalogPrices;
use PagaPress\Modules\Delivery\Customer;
use PagaPress\Modules\Delivery\Reminders;
use PagaPress\Modules\Promotions\RanOut;
use PagaPress\Modules\Promotions\RuleSchema;
use PagaPress\Modules\Recovery\Payments;
use PagaPress\Modules\Recovery\SmsReplies;

/** Usage limits, choices in offers, failed payments, STOP and delivery reminders (1.7.0). */
class ListSixTest extends PagaPress_TestCase {

	private function limited( array $limits, array $used ): array {
		$rules = RuleSchema::compile( array( array( 'id' => 7, 'name' => 'First hundred', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'limits' => $limits ) ) )['rules'];
		$ctx   = CartContext::from_array( array( 'lines' => array( 'a' => array( 'product_id' => 1, 'price' => 100, 'qty' => 1 ) ), 'now' => 1767225600, 'uses' => static function ( $id ) use ( $used ) { return 7 === $id ? $used : array(); } ) );
		return ( new Engine() )->run( $ctx, $rules );
	}

	public function test_a_promotion_stops_after_its_last_order() {
		$this->assertEquals( 10.0, $this->limited( array( 'total' => 100 ), array( 'all' => 99, 'mine' => 5 ) )['savings'] );
		$res = $this->limited( array( 'total' => 100 ), array( 'all' => 100, 'mine' => 0 ) );
		$this->assertEquals( 0.0, $res['savings'] );
		$this->assertSame( 'limit_total', $res['trace'][0]['reason'] );
	}

	public function test_a_customer_gets_it_only_so_often() {
		$this->assertEquals( 10.0, $this->limited( array( 'customer' => 1 ), array( 'all' => 500, 'mine' => 0 ) )['savings'] );
		$res = $this->limited( array( 'customer' => 1 ), array( 'all' => 500, 'mine' => 1 ) );
		$this->assertEquals( 0.0, $res['savings'] );
		$this->assertSame( 'limit_customer', $res['trace'][0]['reason'] );
	}

	public function test_no_limit_asks_nobody() {
		$this->assertEquals( 10.0, $this->limited( array(), array( 'all' => 9999, 'mine' => 9999 ) )['savings'] );
		$this->assertFalse( Limits::has( RuleSchema::normalize( array( 'limits' => array( 'total' => '', 'customer' => -3 ) ) ) ) );
	}

	public function test_prices_for_everybody_leave_out_what_a_customer_may_use_once() {
		$rule = array( 'id' => 1, 'name' => 'Sale', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) );
		$this->assertCount( 1, CatalogPrices::public_rules( RuleSchema::compile( array( $rule + array( 'limits' => array( 'total' => 5 ) ) ) )['rules'] ) );
		$this->assertCount( 0, CatalogPrices::public_rules( RuleSchema::compile( array( $rule + array( 'limits' => array( 'customer' => 1 ) ) ) )['rules'] ) );
		$this->assertTrue( RuleSchema::needs_history( RuleSchema::normalize( $rule + array( 'limits' => array( 'customer' => 1 ) ) ) ) );
	}

	public function test_an_offer_lists_every_combination_that_exists() {
		$options = array( 'attribute_size' => array( 'S', 'L' ), 'attribute_colour' => array( 'red', 'blue' ) );
		$this->assertSame( array( array( 'attribute_size' => 'S', 'attribute_colour' => 'red' ) ), Choices::combine( array( 'attribute_size' => 'S', 'attribute_colour' => 'red' ), $options, 100 ) );
		$this->assertSame( array( array( 'attribute_size' => 'S', 'attribute_colour' => 'red' ), array( 'attribute_size' => 'S', 'attribute_colour' => 'blue' ) ), Choices::combine( array( 'attribute_size' => 'S', 'attribute_colour' => '' ), $options, 100 ) );
		$this->assertCount( 3, Choices::combine( array( 'attribute_size' => '', 'attribute_colour' => '' ), $options, 3 ) );
		$this->assertSame( array(), Choices::combine( array( 'attribute_fit' => '' ), $options, 100 ), 'an open option without values cannot be sold' );
		$this->assertSame( Choices::key( 5, array( 'a' => '1', 'b' => '2' ) ), Choices::key( 5, array( 'b' => '2', 'a' => 1 ) ) );
		$this->assertTrue( Choices::key( 5, array( 'a' => '1' ) ) !== Choices::key( 5, array( 'a' => '2' ) ) );
	}

	public function test_who_gets_the_email_after_a_failed_payment() {
		$order = array( 'via' => 'checkout', 'unpaid' => true, 'email' => true, 'quiet' => 1800, 'minutes' => 30, 'hour' => false );
		$this->assertSame( '', Payments::reason( $order ) );
		$this->assertSame( '', Payments::reason( array( 'via' => 'store-api' ) + $order ) );
		$this->assertSame( 'wait', Payments::reason( array( 'quiet' => 1799 ) + $order ), 'still trying to pay' );
		$this->assertSame( 'wait', Payments::reason( array( 'hour' => true ) + $order ), 'enough for this hour' );
		$this->assertSame( 'wait', Payments::reason( array( 'unpaid' => false ) + $order ) );
		foreach ( array( 'admin', 'subscription', 'pagapress_upsell', '' ) as $via ) {
			$this->assertSame( 'not_checkout', Payments::reason( array( 'via' => $via ) + $order ) );
		}
		$this->assertSame( 'no_email', Payments::reason( array( 'email' => false ) + $order ) );
	}

	public function test_only_the_word_alone_stops_text_messages() {
		foreach ( array( 'STOP', ' stop ', 'Stop.', '"STOP"', 'unsubscribe', 'CANCEL' ) as $text ) {
			$this->assertSame( 'stop', SmsReplies::word( $text ), $text );
		}
		foreach ( array( 'please stop by', 'Can I cancel my order?', '', 'ok' ) as $text ) {
			$this->assertSame( '', SmsReplies::word( $text ), $text );
		}
		$this->assertSame( 'start', SmsReplies::word( 'Start' ) );
		$this->assertSame( 'stop', SmsReplies::word( 'ARRET', 'STOP' ), 'Twilio knows the words of other languages' );
		$this->assertSame( '', SmsReplies::word( 'info', 'HELP' ) );
	}

	/** Worked out with Twilio's own library (getExpectedTwilioSignature). */
	public function test_twilio_signature() {
		$fields = array( 'To' => '+18005551212', 'Body' => 'STOP', 'From' => '+14158675310', 'AccountSid' => 'AC1' );
		$this->assertSame( 'Qo3PHXQxVdGdRgSLeeEEaOJhz3I=', SmsReplies::signature( 'https://mycompany.com/myapp.php?foo=1&bar=2', $fields, '12345' ) );
	}

	public function test_until_when_the_date_can_be_changed() {
		$rome = new DateTimeZone( 'Europe/Rome' );
		$this->assertSame( '2027-01-03 09:00', Customer::closes( '2027-01-04', '09:00', 24, $rome )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2027-01-03 00:00', Customer::closes( '2027-01-04', '', 24, $rome )->format( 'Y-m-d H:i' ), 'no time: from the start of the day' );
		$this->assertSame( '2027-01-04 09:00', Customer::closes( '2027-01-04', '09:00', 0, $rome )->format( 'Y-m-d H:i' ) );
	}

	public function test_when_a_reminder_is_due() {
		$this->assertTrue( Reminders::due( '2027-01-05', '', '2027-01-02', '2027-01-04' ) );
		$this->assertFalse( Reminders::due( '2027-01-05', '2027-01-05', '2027-01-02', '2027-01-04' ), 'only once' );
		$this->assertTrue( Reminders::due( '2027-01-05', '2027-01-03', '2027-01-02', '2027-01-04' ), 'the date was changed' );
		$this->assertFalse( Reminders::due( '2027-01-05', '', '2027-01-04', '2027-01-04' ), 'ordered today' );
		$this->assertFalse( Reminders::due( '2027-01-04', '', '2027-01-02', '2027-01-04' ), 'today is too late' );
		$this->assertTrue( Reminders::due( '2027-01-05', '2027-01-05|2', '2027-01-02', '2027-01-04' ) );
		$this->assertFalse( Reminders::due( '2027-01-05', '2027-01-05|3', '2027-01-02', '2027-01-04' ), 'enough tries' );
		$this->assertFalse( Reminders::good_hour( 9 ) );
		$this->assertTrue( Reminders::good_hour( 10 ) );
		$this->assertFalse( Reminders::good_hour( 20 ) );
	}

	public function test_a_promotion_that_ran_out_while_ordering() {
		$trace = array( array( 'id' => 7, 'status' => 'skipped', 'reason' => 'limit_total' ), array( 'id' => 8, 'status' => 'skipped', 'reason' => 'no_matching_items' ), array( 'id' => 9, 'status' => 'skipped', 'reason' => 'limit_customer' ) );
		$this->assertSame( array( 7 ), RanOut::gone( array( 7, 8 ), $trace ) );
		$this->assertSame( array(), RanOut::gone( array(), $trace ), 'they never saw it' );
	}
}
