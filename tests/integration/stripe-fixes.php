<?php
/**
 * Integration: fixes from the plan 5 review — clearing bank debits, saved cards off, stuck past due,
 * a retry while the customer is paying, unexpected Stripe errors, and the newest card and mandate.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\Retries;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_use_test_stripe();
add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_h    = WC_Stripe_Order_Helper::get_instance();
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Fix test' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function () use ( $ashbsb_prod, $ashbsb_h ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'fix@example.com' );
	$o->set_payment_method( 'stripe_ashbsbtest' );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	$ashbsb_h->update_stripe_customer_id( $o, 'cus_f' );
	$ashbsb_h->update_stripe_source_id( $o, 'pm_old' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) ), 'T' );
};
$ashbsb_job = static fn( int $id ) => as_next_scheduled_action( 'ashbsb_retry', array( $id ), 'ashbsb' );

// 1. A bank debit still clearing (on-hold) is not a decline.
Ashbsb_Test_Stripe_Gateway::$outcome = 'onhold';
$s1 = $ashbsb_new();
$r1 = Runner::run( $s1->id() );
ashbsb_check( false === $ashbsb_job( $r1->get_id() ), 'on-hold: no retry queued' );
ashbsb_check( 'active' === Subscription::get_fresh( $s1->id() )->status(), 'on-hold: still active' );

// 2. Stripe's saved cards turned off: renewals stay manual (an off-session charge could never work).
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
ashbsb_check( ! Runner::payer( $ashbsb_new() ) instanceof AutoPayer, 'saved cards off: manual renewals' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

// 3a. Past due is refused (checked under the subscription lock) when nothing is unpaid, so a payment that lands
// between a decline and the move to past due can't leave a paid subscription on hold.
$s3 = $ashbsb_new();
ashbsb_check( false === Subscription::get_fresh( $s3->id() )->move_to( 'past_due' ), 'nothing unpaid: past due refused' );
ashbsb_check( 'active' === Subscription::get_fresh( $s3->id() )->status(), 'nothing unpaid: still active' );

// 3b. Past due with nothing unpaid (a missed reactivation) is healed by the hourly sweep.
$s3b = $ashbsb_new();
$o3b = wc_get_order( $s3b->id() );
$o3b->update_meta_data( Subscription::STATUS, 'past_due' );
$o3b->save();
$s3b->set_next_payment( new DateTimeImmutable( '-40 days', new DateTimeZone( 'UTC' ) ) );
Runner::sweep();
$ashbsb_back = Subscription::get_fresh( $s3b->id() );
ashbsb_check( 'active' === $ashbsb_back->status() && $ashbsb_back->next_payment() > new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), 'sweep heals a stuck past due' );

// 4. A retry while the customer is paying the pay link themselves: no off-session charge, retry later.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$s4 = $ashbsb_new();
$r4 = Runner::run( $s4->id() );
$o4 = wc_get_order( $r4->get_id() );
$ashbsb_h->update_stripe_intent_id( $o4, 'pi_customer_on_session' );
$o4->save();
$ashbsb_before = count( Ashbsb_Test_Stripe_Gateway::$charged );
Retries::run( $r4->get_id() );
ashbsb_check( $ashbsb_before === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'customer paying: retry does not charge' );
ashbsb_check( false !== $ashbsb_job( $r4->get_id() ), 'customer paying: retry pushed later' );

// 5. An unexpected Stripe error is handled like a decline (retries still scheduled).
Ashbsb_Test_Stripe_Gateway::$outcome = 'throw';
$s5 = $ashbsb_new();
$r5 = Runner::run( $s5->id() );
$ashbsb_r5 = null !== $r5 ? $r5->get_id() : (int) ( Subscription::get_fresh( $s5->id() )->renewal_ids()[0] ?? 0 );
ashbsb_check( $ashbsb_r5 > 0 && false !== $ashbsb_job( $ashbsb_r5 ), 'Stripe error: retry scheduled' );

// 6. The newest card (and mandate) is used: paying a renewal with a new card updates the subscription.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$s6 = $ashbsb_new();
$p6 = wc_get_order( $s6->id() );
$ashbsb_h->update_stripe_mandate_id( $p6, 'mandate_1' );
$p6->save();
$r6 = Runner::run( $s6->id() );
ashbsb_check( 'mandate_1' === end( Ashbsb_Test_Stripe_Gateway::$charged )[3], 'mandate copied to the renewal' );
$o6 = wc_get_order( $r6->get_id() );
$ashbsb_h->update_stripe_source_id( $o6, 'pm_new' );
$o6->save();
$o6->payment_complete( 'paid_with_new_card' );
ashbsb_check( 'pm_new' === $ashbsb_h->get_stripe_source_id( wc_get_order( $s6->id() ) ), 'new card saved on the subscription' );

echo "OK stripe-fixes\n";
