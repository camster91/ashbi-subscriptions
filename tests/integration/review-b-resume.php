<?php
/**
 * Integration (review I2 and I6): a run that stopped after the renewal order was saved, but before the date moved
 * on and payment was asked for (a crash, a timeout, or a second runner arriving early), is picked up where it
 * stopped: payment is asked for once, and the subscription is not put on hold for an order nobody was asked to pay.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\RenewalFactory;
use Ashbi\Subscriptions\Renewal\Retries;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\RenewalLock;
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
$ashbsb_now  = static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', $ashbsb_utc );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Resume test' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function ( string $method ) use ( $ashbsb_prod, $ashbsb_utc ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'resume@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	if ( 0 === strpos( $method, 'stripe' ) ) {
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_resume' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_resume' );
	}
	$o->calculate_totals();
	$o->save();
	$due = new DateTimeImmutable( '-1 hour', $ashbsb_utc );
	return Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $due->format( 'j' ), 'active', $due, 'T' );
};
// The state a run leaves when it stops right after saving the renewal order: date claimed and tied to the order,
// next payment not moved, nothing asked of the customer.
$ashbsb_crash = static function ( Subscription $sub ): WC_Order {
	$due = $sub->next_payment();
	ashbsb_check( RenewalLock::take( $sub->id(), $due ), 'setup: billing date claimed' );
	return RenewalFactory::create( $sub, $due, static fn( int $id ) => RenewalLock::attach_order( $sub->id(), $due, $id ) );
};
$ashbsb_invoices = static fn( int $order_id ): int => count(
	array_filter(
		wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order_id ) ), 'content' ),
		static fn( $n ) => false !== strpos( $n, 'payment requested from the customer' )
	)
);

// 1. Manual payment: the run picks up the saved order, sends the invoice once and moves the date on.
$s1 = $ashbsb_new( 'cheque' );
$r1 = $ashbsb_crash( $s1 );
ashbsb_check( 0 === $ashbsb_invoices( $r1->get_id() ), 'setup: nobody asked to pay yet' );
Runner::run( $s1->id() );
$f1 = Subscription::get_fresh( $s1->id() );
ashbsb_check( 'active' === $f1->status(), 'manual: not put on hold, got ' . $f1->status() );
ashbsb_check( 1 === $ashbsb_invoices( $r1->get_id() ), 'manual: invoice sent once for the saved order' );
ashbsb_check( $f1->next_payment() > $ashbsb_now(), 'manual: next payment moved on' );
ashbsb_check( 1 === count( $f1->renewal_ids() ), 'manual: no second renewal order' );
Runner::run( $s1->id() );
Runner::request_payment( $f1, wc_get_order( $r1->get_id() ) ); // The first runner carrying on after a slow moment.
ashbsb_check( 1 === $ashbsb_invoices( $r1->get_id() ) && 'active' === Subscription::get_fresh( $s1->id() )->status(), 'manual: asked once only' );

// 2. Stripe: the saved order is charged exactly once.
Ashbsb_Test_Stripe_Gateway::$outcome = 'paid';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$s2 = $ashbsb_new( 'stripe_ashbsbtest' );
$r2 = $ashbsb_crash( $s2 );
Runner::run( $s2->id() );
ashbsb_check( 1 === count( Ashbsb_Test_Stripe_Gateway::$charged ) && $r2->get_id() === Ashbsb_Test_Stripe_Gateway::$charged[0][0], 'stripe: the saved order charged once, got ' . wp_json_encode( Ashbsb_Test_Stripe_Gateway::$charged ) );
ashbsb_check( wc_get_order( $r2->get_id() )->is_paid() && 'active' === Subscription::get_fresh( $s2->id() )->status(), 'stripe: paid and active' );
Runner::run( $s2->id() );
Runner::request_payment( Subscription::get_fresh( $s2->id() ), wc_get_order( $r2->get_id() ) );
ashbsb_check( 1 === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'stripe: never charged twice' );

// 3. A charge was already tried for that order (declined, retries queued): it is not charged again here,
// and the subscription is left to the retries rather than put on hold.
Ashbsb_Test_Stripe_Gateway::$charged = array();
$s3 = $ashbsb_new( 'stripe_ashbsbtest' );
$r3 = $ashbsb_crash( $s3 );
$o3 = wc_get_order( $r3->get_id() );
$o3->update_meta_data( Retries::FIRST_FAILURE, (string) time() );
$o3->save();
$o3->update_status( 'failed' );
Runner::run( $s3->id() );
ashbsb_check( array() === Ashbsb_Test_Stripe_Gateway::$charged, 'tried already: no charge from the runner' );
ashbsb_check( 'active' === Subscription::get_fresh( $s3->id() )->status(), 'tried already: retries decide, not past due' );
ashbsb_check( Subscription::get_fresh( $s3->id() )->next_payment() > $ashbsb_now(), 'tried already: date moved on' );

// 4. An unpaid renewal from an earlier date still puts the subscription on hold (unchanged).
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$s4 = $ashbsb_new( 'cheque' );
$r4 = Runner::run( $s4->id() );
ashbsb_check( $r4 instanceof WC_Order && $r4->needs_payment(), 'setup: an unpaid renewal' );
Subscription::get_fresh( $s4->id() )->set_next_payment( new DateTimeImmutable( '-1 minute', $ashbsb_utc ) ); // The next date has come round.
Runner::run( $s4->id() );
ashbsb_check( 'past_due' === Subscription::get_fresh( $s4->id() )->status(), 'earlier unpaid renewal: past due as before' );

echo "OK review-b-resume\n";
