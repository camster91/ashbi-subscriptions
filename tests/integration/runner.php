<?php
/**
 * Integration: the renewal runner — one renewal per billing date, schedule advances from the due date,
 * status rules respected, manual payment by WooCommerce's invoice email.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_d    = static fn( string $s ): DateTimeImmutable => new DateTimeImmutable( $s, $ashbsb_utc );
$ashbsb_user = wp_insert_user( array( 'user_login' => 'runner' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'runner' . wp_rand() . '@example.com', 'role' => 'customer' ) );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Runner test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();

// Capture outgoing mail instead of sending it.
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
$ashbsb_invoices = static fn(): int => count( array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'invoice' ) || false !== stripos( (string) $m['subject'], 'details for order' ) ) );

$ashbsb_new = static function ( string $status, string $next, string $freq = '2_week', int $anchor = 31 ) use ( $ashbsb_user, $ashbsb_prod, $ashbsb_d ): Subscription {
	$o    = wc_create_order( array( 'customer_id' => $ashbsb_user ) );
	$o->set_billing_email( 'runner@example.com' );
	$o->set_payment_method( 'cheque' );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1, array( 'subtotal' => 19.8, 'total' => 19.8 ) ) );
	$line->update_meta_data( '_ashbsb_frequency', $freq );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from_key( $freq ), $anchor, $status, $ashbsb_d( $next ), 'T' );
};
$ashbsb_renewals = static fn( Subscription $s ): array => Subscription::get( $s->id() )->renewal_ids();

// Due active subscription: one pending renewal at the agreed price, invoice sent, schedule advanced.
$ashbsb_sub = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_ren = Runner::run( $ashbsb_sub->id(), $ashbsb_d( '2027-01-31 10:05:00' ) );
ashbsb_check( $ashbsb_ren instanceof WC_Order && 'pending' === $ashbsb_ren->get_status(), 'pending renewal created' );
ashbsb_check( 19.8 === (float) $ashbsb_ren->get_total(), 'agreed price' );
ashbsb_check( 1 === $ashbsb_invoices(), 'invoice email sent, mails: ' . wp_json_encode( array_column( $GLOBALS['ashbsb_mail'], 'subject' ) ) );
ashbsb_check( '2027-02-14 10:00:00' === Subscription::get( $ashbsb_sub->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'next payment two weeks after the due date' );

// Run again: nothing new.
ashbsb_check( null === Runner::run( $ashbsb_sub->id(), $ashbsb_d( '2027-01-31 10:06:00' ) ), 'second run does nothing' );
ashbsb_check( 1 === count( $ashbsb_renewals( $ashbsb_sub ) ) && 1 === $ashbsb_invoices(), 'still one renewal, one invoice' );

// Three days late: renews once, next is one period after the due date (not after now).
$ashbsb_late = $ashbsb_new( 'active', '2027-01-31 10:00:00', '1_month', 31 );
Runner::run( $ashbsb_late->id(), $ashbsb_d( '2027-02-03 09:00:00' ) );
ashbsb_check( 1 === count( $ashbsb_renewals( $ashbsb_late ) ), 'late job renews once' );
ashbsb_check( '2027-02-28 10:00:00' === Subscription::get( $ashbsb_late->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'next from the due date, month end kept' );

// Trial ends: becomes active and renews.
$ashbsb_trial = $ashbsb_new( 'trial', '2027-01-31 10:00:00' );
ashbsb_check( Runner::run( $ashbsb_trial->id(), $ashbsb_d( '2027-01-31 10:00:00' ) ) instanceof WC_Order && 'active' === Subscription::get( $ashbsb_trial->id() )->status(), 'trial renews and becomes active' );

// Not yet due: nothing.
$ashbsb_future = $ashbsb_new( 'active', '2027-03-01 10:00:00' );
ashbsb_check( null === Runner::run( $ashbsb_future->id(), $ashbsb_d( '2027-02-01 00:00:00' ) ) && array() === $ashbsb_renewals( $ashbsb_future ), 'not due: nothing' );

// Paused: nothing. Paused until a date that has passed: resumes and renews at that date.
$ashbsb_paused = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_paused->move_to( 'paused' );
ashbsb_check( null === Runner::run( $ashbsb_paused->id(), $ashbsb_d( '2027-02-01 00:00:00' ) ) && array() === $ashbsb_renewals( $ashbsb_paused ), 'paused: no renewal' );
Subscription::get( $ashbsb_paused->id() )->set_pause_until( $ashbsb_d( '2027-02-28 10:00:00' ) );
$ashbsb_resumed = Runner::run( $ashbsb_paused->id(), $ashbsb_d( '2027-02-28 10:01:00' ) );
$ashbsb_ps      = Subscription::get( $ashbsb_paused->id() );
ashbsb_check( 'active' === $ashbsb_ps->status() && null === $ashbsb_ps->pause_until(), 'timed pause ends' );
ashbsb_check( $ashbsb_resumed instanceof WC_Order && '2027-03-14 10:00:00' === $ashbsb_ps->next_payment()->format( 'Y-m-d H:i:s' ), 'renews at the resume date, then on schedule' );

// Pending cancel at period end: cancelled, no renewal.
$ashbsb_pc = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_pc->move_to( 'pending_cancel' );
ashbsb_check( null === Runner::run( $ashbsb_pc->id(), $ashbsb_d( '2027-01-31 10:00:00' ) ), 'period end: no order' );
ashbsb_check( 'cancelled' === Subscription::get( $ashbsb_pc->id() )->status() && array() === $ashbsb_renewals( $ashbsb_pc ) && null === Subscription::get( $ashbsb_pc->id() )->next_payment(), 'cancel finished, nothing billed' );

// Cancelled after the job was queued.
$ashbsb_c = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_c->move_to( 'cancelled' );
ashbsb_check( null === Runner::run( $ashbsb_c->id(), $ashbsb_d( '2027-02-01 00:00:00' ) ) && array() === $ashbsb_renewals( $ashbsb_c ), 'cancelled: never renewed' );

// Price raised after checkout: agreed price.
$ashbsb_prod->set_regular_price( '40' );
$ashbsb_prod->save();
$ashbsb_rp = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
ashbsb_check( 19.8 === (float) Runner::run( $ashbsb_rp->id(), $ashbsb_d( '2027-01-31 10:00:00' ) )->get_total(), 'price rise ignored' );

// A failure before the order exists releases the date so a later run can renew.
$ashbsb_broken = Subscription::start( wc_create_order( array( 'customer_id' => $ashbsb_user ) ), Frequency::from( 'week', 2 ), 31, 'active', $ashbsb_d( '2027-01-31 10:00:00' ), 'T' );
ashbsb_check( null === Runner::run( $ashbsb_broken->id(), $ashbsb_d( '2027-01-31 10:00:00' ) ), 'no lines: no renewal, no crash' );
ashbsb_check( \Ashbi\Subscriptions\RenewalLock::take( $ashbsb_broken->id(), $ashbsb_d( '2027-01-31 10:00:00' ) ), 'the billing date was released' );

// Sweep: renews due subscriptions only.
$ashbsb_s1 = $ashbsb_new( 'active', '2027-04-01 10:00:00' );
$ashbsb_s2 = $ashbsb_new( 'past_due', '2027-04-01 09:00:00' );
$ashbsb_s3 = $ashbsb_new( 'active', '2027-05-01 10:00:00' );
Runner::sweep( $ashbsb_d( '2027-04-01 11:00:00' ) );
ashbsb_check( 1 === count( $ashbsb_renewals( $ashbsb_s1 ) ) && array() === $ashbsb_renewals( $ashbsb_s2 ) && array() === $ashbsb_renewals( $ashbsb_s3 ), 'sweep renews the due ones only (never past due)' );

echo "OK runner\n";
