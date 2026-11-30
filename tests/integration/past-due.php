<?php
/**
 * Integration: an unpaid renewal stops further renewals (past due); paying it reactivates.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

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
$ashbsb_at   = static fn( string $rel ): DateTimeImmutable => new DateTimeImmutable( $rel, $ashbsb_utc );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Past due test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function ( DateTimeImmutable $next ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'pastdue@example.com' );
	$o->set_payment_method( 'cheque' );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_week' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'week', 1 ), (int) $next->format( 'j' ), 'active', $next, 'T' );
};

// A weekly subscription renews; its invoice stays unpaid.
$ashbsb_sub = $ashbsb_new( $ashbsb_at( '-8 days' ) );
$ashbsb_ren = Runner::run( $ashbsb_sub->id(), $ashbsb_at( '-8 days' ) );
ashbsb_check( $ashbsb_ren instanceof WC_Order && $ashbsb_ren->needs_payment(), 'first renewal is waiting for payment' );
ashbsb_check( $ashbsb_ren->get_id() === Subscription::get_fresh( $ashbsb_sub->id() )->unpaid_renewal_id(), 'unpaid renewal found' );

// At the next date: no second renewal, the subscription is past due, and the customer is told.
$GLOBALS['ashbsb_mail'] = array();
ashbsb_check( null === Runner::run( $ashbsb_sub->id() ), 'no second renewal while one is unpaid' );
$ashbsb_f = Subscription::get_fresh( $ashbsb_sub->id() );
ashbsb_check( 'past_due' === $ashbsb_f->status() && 1 === count( $ashbsb_f->renewal_ids() ), 'past due, still one renewal' );
$ashbsb_failed = array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'payment' ) );
ashbsb_check( 1 === count( $ashbsb_failed ), 'payment failed email sent, mails: ' . wp_json_encode( array_column( $GLOBALS['ashbsb_mail'], 'subject' ) ) );
ashbsb_check( 1 === preg_match( '#order-pay[/=]' . $ashbsb_ren->get_id() . '\b#', (string) current( $ashbsb_failed )['message'] ), 'email carries the pay link' );
ashbsb_check( null === Schedule::next_job( $ashbsb_sub->id() ), 'no renewal job while past due' );
ashbsb_check( null === Runner::run( $ashbsb_sub->id() ) && 1 === count( Subscription::get_fresh( $ashbsb_sub->id() )->renewal_ids() ), 'past due is never renewed' );

// Paying the outstanding renewal reactivates with a future date and one job.
wc_get_order( $ashbsb_ren->get_id() )->payment_complete( 'paid_late' );
$ashbsb_f = Subscription::get_fresh( $ashbsb_sub->id() );
ashbsb_check( 'active' === $ashbsb_f->status(), 'active again once paid' );
ashbsb_check( $ashbsb_f->next_payment() > $ashbsb_at( 'now' ), 'next date in the future' );
ashbsb_check( null !== Schedule::next_job( $ashbsb_sub->id() ) && $ashbsb_f->next_payment()->getTimestamp() === Schedule::next_job( $ashbsb_sub->id() ), 'one renewal job at the new date' );
ashbsb_check( 0 === $ashbsb_f->unpaid_renewal_id(), 'nothing unpaid' );

// A paid renewal on an active subscription just keeps going.
$ashbsb_ok  = $ashbsb_new( $ashbsb_at( '-1 hour' ) );
$ashbsb_okr = Runner::run( $ashbsb_ok->id() );
$ashbsb_before = Subscription::get_fresh( $ashbsb_ok->id() )->next_payment();
wc_get_order( $ashbsb_okr->get_id() )->update_status( 'processing' );
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_ok->id() )->status() && $ashbsb_before == Subscription::get_fresh( $ashbsb_ok->id() )->next_payment(), 'on-time payment changes nothing' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual

echo "OK past-due\n";
