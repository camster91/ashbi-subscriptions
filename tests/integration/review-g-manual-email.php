<?php
/**
 * Integration (review M4): customers who pay renewals themselves (an invoice with a pay link) are not told
 * "we couldn't take your payment" when an invoice is still unpaid: nothing was tried. Card customers whose
 * charge was declined still get that wording.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_use_test_stripe();
$GLOBALS['ashbsb_mail'] = array();
add_filter(
	'pre_wp_mail',
	static function ( $r, $atts ) {
		$GLOBALS['ashbsb_mail'][] = $atts;
		return true;
	},
	10,
	2
);
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Manual email test' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function ( string $method ) use ( $ashbsb_prod, $ashbsb_utc ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'manual-email@example.com' );
	$o->set_billing_first_name( 'Sam' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_me' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_me' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', $ashbsb_utc ), 'T' );
};
$ashbsb_failed_mail = static function (): ?array {
	foreach ( $GLOBALS['ashbsb_mail'] as $m ) {
		if ( false !== stripos( (string) $m['subject'], 'subscription' ) && false !== stripos( (string) $m['subject'], 'payment' ) ) {
			return $m;
		}
	}
	return null;
};
$ashbsb_couldnt = static fn( string $text ): bool => 1 === preg_match( '/couldn(’|\'|&#8217;)t take/i', $text );

// Manual: the invoice is still unpaid when the next date comes round.
$s1 = $ashbsb_new( 'cheque' );
$r1 = Runner::run( $s1->id() );
ashbsb_check( $r1 instanceof WC_Order, 'setup: invoice sent' );
Subscription::get_fresh( $s1->id() )->set_next_payment( new DateTimeImmutable( '-1 minute', $ashbsb_utc ) );
$GLOBALS['ashbsb_mail'] = array();
Runner::run( $s1->id() );
ashbsb_check( 'past_due' === Subscription::get_fresh( $s1->id() )->status(), 'setup: on hold until paid' );
$ashbsb_m = $ashbsb_failed_mail();
ashbsb_check( null !== $ashbsb_m, 'the customer is emailed, mails: ' . wp_json_encode( array_column( $GLOBALS['ashbsb_mail'], 'subject' ) ) );
ashbsb_check( ! $ashbsb_couldnt( (string) $ashbsb_m['subject'] . ' ' . (string) $ashbsb_m['message'] ), 'manual: not told a payment was declined' );
ashbsb_check( false !== stripos( (string) $ashbsb_m['message'], 'still due' ), 'manual: told the payment is still due' );
ashbsb_check( 1 === preg_match( '#order-pay[/=]' . $r1->get_id() . '\b#', (string) $ashbsb_m['message'] ), 'manual: with the pay link' );

// Card: a declined charge keeps the "couldn't take" wording.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$s2 = $ashbsb_new( 'stripe_ashbsbtest' );
$r2 = Runner::run( $s2->id() );
ashbsb_check( $r2 instanceof WC_Order, 'setup: card renewal declined' );
$GLOBALS['ashbsb_mail'] = array();
ashbsb_check( Subscription::get_fresh( $s2->id() )->move_to( 'past_due', 'retries used up' ), 'setup: past due after retries' );
$ashbsb_m2 = $ashbsb_failed_mail();
ashbsb_check( null !== $ashbsb_m2 && $ashbsb_couldnt( (string) $ashbsb_m2['message'] ), 'card: told the payment could not be taken' );

echo "OK review-g-manual-email\n";
