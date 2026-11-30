<?php
/**
 * Integration: declined automatic renewals are retried on schedule, then the subscription is past due;
 * a retry never charges a paid, cancelled or paused subscription.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Retries;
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

// The retry setting.
update_option( Settings::RETRY_DAYS, '5, 1, 99, x, 0, 3,3' );
ashbsb_check( array( 1, 3, 5, 14 ) === Settings::retry_days(), 'cleaned: ' . wp_json_encode( Settings::retry_days() ) );
update_option( Settings::RETRY_DAYS, '1,2,3,4,5,6,7' );
ashbsb_check( 5 === count( Settings::retry_days() ), 'at most 5 retries' );
update_option( Settings::RETRY_DAYS, '' );
ashbsb_check( array() === Settings::retry_days(), 'empty: no retries' );
delete_option( Settings::RETRY_DAYS );
ashbsb_check( array( 1, 3, 5 ) === Settings::retry_days(), 'default 1, 3, 5' );

$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Retry test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function () use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'retry@example.com' );
	$o->set_payment_method( 'stripe_ashbsbtest' );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_r' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_r' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) ), 'T' );
};
$ashbsb_job = static fn( int $renewal_id ): ?int => ( static function ( $t ) {
	return is_int( $t ) ? $t : null;
} )( as_next_scheduled_action( 'ashbsb_retry', array( $renewal_id ), 'ashbsb' ) );

// Declined: retries after 1, 3 and 5 days from the first failure, then past due with the payment-failed email.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_sub = $ashbsb_new();
$ashbsb_ren = Runner::run( $ashbsb_sub->id() );
$ashbsb_t0  = (int) wc_get_order( $ashbsb_ren->get_id() )->get_meta( '_ashbsb_first_failure' );
ashbsb_check( $ashbsb_t0 > 0 && $ashbsb_t0 + DAY_IN_SECONDS === $ashbsb_job( $ashbsb_ren->get_id() ), 'first retry a day after the failure' );
Retries::run( $ashbsb_ren->get_id() );
ashbsb_check( $ashbsb_t0 + 3 * DAY_IN_SECONDS === $ashbsb_job( $ashbsb_ren->get_id() ), 'second retry on day 3' );
Retries::run( $ashbsb_ren->get_id() );
ashbsb_check( $ashbsb_t0 + 5 * DAY_IN_SECONDS === $ashbsb_job( $ashbsb_ren->get_id() ), 'third retry on day 5' );
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_sub->id() )->status(), 'still active while retrying' );
$GLOBALS['ashbsb_mail'] = array();
Retries::run( $ashbsb_ren->get_id() );
ashbsb_check( null === $ashbsb_job( $ashbsb_ren->get_id() ), 'no more retries' );
ashbsb_check( 'past_due' === Subscription::get_fresh( $ashbsb_sub->id() )->status(), 'past due after the last retry' );
ashbsb_check( 4 === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'charged 4 times in total (1 + 3 retries), got ' . count( Ashbsb_Test_Stripe_Gateway::$charged ) );
ashbsb_check( 1 === count( array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'payment' ) ) ), 'payment failed email once' );
Retries::run( $ashbsb_ren->get_id() );
ashbsb_check( 4 === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'a stray retry after the last one charges nothing' );

// A retry that succeeds: paid, no more retries, still active.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$ashbsb_s2 = $ashbsb_new();
$ashbsb_r2 = Runner::run( $ashbsb_s2->id() );
Ashbsb_Test_Stripe_Gateway::$outcome = 'paid';
Retries::run( $ashbsb_r2->get_id() );
ashbsb_check( wc_get_order( $ashbsb_r2->get_id() )->is_paid() && null === $ashbsb_job( $ashbsb_r2->get_id() ) && 'active' === Subscription::get_fresh( $ashbsb_s2->id() )->status(), 'retry paid it; retries stop' );

// Review Focus 1: a retry after the customer paid the pay link charges nothing.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$ashbsb_s3 = $ashbsb_new();
$ashbsb_r3 = Runner::run( $ashbsb_s3->id() );
wc_get_order( $ashbsb_r3->get_id() )->payment_complete( 'paid_by_link' );
ashbsb_check( null === $ashbsb_job( $ashbsb_r3->get_id() ), 'paying removes the queued retry' );
$ashbsb_before = count( Ashbsb_Test_Stripe_Gateway::$charged );
Retries::run( $ashbsb_r3->get_id() );
ashbsb_check( $ashbsb_before === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'retry after payment: no charge' );

// Review Focus 2: a retry after a cancel or a pause charges nothing.
foreach ( array( 'cancelled', 'paused' ) as $ashbsb_to ) {
	$ashbsb_s4 = $ashbsb_new();
	$ashbsb_r4 = Runner::run( $ashbsb_s4->id() );
	Subscription::get_fresh( $ashbsb_s4->id() )->move_to( $ashbsb_to );
	$ashbsb_before = count( Ashbsb_Test_Stripe_Gateway::$charged );
	Retries::run( $ashbsb_r4->get_id() );
	ashbsb_check( $ashbsb_before === count( Ashbsb_Test_Stripe_Gateway::$charged ), "retry after $ashbsb_to: no charge" );
}

// No retries configured: straight to past due.
update_option( Settings::RETRY_DAYS, '' );
$ashbsb_s5 = $ashbsb_new();
Runner::run( $ashbsb_s5->id() );
ashbsb_check( 'past_due' === Subscription::get_fresh( $ashbsb_s5->id() )->status(), 'no retries: past due at once' );
delete_option( Settings::RETRY_DAYS );

echo "OK retries\n";
