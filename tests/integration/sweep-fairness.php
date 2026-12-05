<?php
/**
 * Integration: the hourly sweep is fair. Subscriptions that stay stuck (renewals that keep failing, past due
 * with an unpaid order) can't crowd out others that need the sweep: each kind is handled separately, and a
 * cursor moves through each kind, so every eligible subscription is reached within a few runs.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_at   = static fn( string $rel ): DateTimeImmutable => new DateTimeImmutable( $rel, $ashbsb_utc );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Sweep fairness' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();

/**
 * A subscription. Without $lines the first order has no subscription line, so building its renewal always fails.
 */
$ashbsb_make = static function ( DateTimeImmutable $next, bool $lines = true, string $created = '' ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'sweep@example.com' );
	$o->set_payment_method( 'cheque' );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	if ( $lines ) {
		$line->update_meta_data( '_ashbsb_frequency', '1_month' );
		$line->update_meta_data( '_ashbsb_unit_price', '10' );
		$line->save();
	}
	if ( '' !== $created ) {
		$o->set_date_created( $created );
	}
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', $next, 'T' );
};
$ashbsb_unpaid = static function ( Subscription $sub ): WC_Order {
	$r = wc_create_order( array( 'customer_id' => 1 ) );
	$r->update_meta_data( Subscription::PARENT, (string) $sub->id() );
	$r->save();
	return $r;
};
$ashbsb_status = static fn( Subscription $s ): string => Subscription::get_fresh( $s->id() )->status();

// The ones that need the sweep are the oldest orders, so a newest-first shortlist would never reach them.
// A pause that ended while its job was missed.
$ashbsb_paused = $ashbsb_make( $ashbsb_at( '+5 days' ), true, '2020-01-01 00:00:00' );
$ashbsb_paused->move_to( 'paused' );
Subscription::get_fresh( $ashbsb_paused->id() )->set_pause_until( $ashbsb_at( '-1 hour' ) );
as_unschedule_all_actions( 'ashbsb_renew', array( $ashbsb_paused->id() ), 'ashbsb' );

// Past due with nothing unpaid any more (a missed reactivation).
$ashbsb_heal = $ashbsb_make( $ashbsb_at( '-3 days' ), true, '2020-01-01 00:00:00' );
$ashbsb_heal_r = $ashbsb_unpaid( $ashbsb_heal );
ashbsb_check( Subscription::get_fresh( $ashbsb_heal->id() )->move_to( 'past_due' ), 'setup: past due' );
$ashbsb_heal_r->update_status( 'cancelled' );

// 60 stuck past-due subscriptions, each with an unpaid renewal and an old pause end date still on it
// (paused, cancelled at period end, then kept after the pause ended).
$ashbsb_stuck = array();
for ( $i = 0; $i < 60; $i++ ) {
	$s = $ashbsb_make( $ashbsb_at( '-3 days' ) );
	$ashbsb_unpaid( $s );
	ashbsb_check( Subscription::get_fresh( $s->id() )->move_to( 'past_due' ), 'setup: stuck past due' );
	Subscription::get_fresh( $s->id() )->set_pause_until( $ashbsb_at( '-2 days' ) );
	$ashbsb_stuck[] = $s;
}

// 60 due subscriptions whose renewal can never be built (every run fails), all older than a healthy due one.
$ashbsb_failing = array();
for ( $i = 0; $i < 60; $i++ ) {
	$ashbsb_failing[] = $ashbsb_make( $ashbsb_at( '-30 days' ), false );
}
$ashbsb_healthy = $ashbsb_make( $ashbsb_at( '-1 hour' ) );
as_unschedule_all_actions( 'ashbsb_renew', array( $ashbsb_healthy->id() ), 'ashbsb' );

$ashbsb_done = static fn(): bool => 'active' === $ashbsb_status( $ashbsb_paused )
	&& 'active' === $ashbsb_status( $ashbsb_heal )
	&& 1 === count( Subscription::get_fresh( $ashbsb_healthy->id() )->renewal_ids() );
$ashbsb_runs = 0;
while ( $ashbsb_runs < 10 && ! $ashbsb_done() ) {
	Runner::sweep();
	++$ashbsb_runs;
}

ashbsb_check( 'active' === $ashbsb_status( $ashbsb_paused ), "the ended pause is resumed within $ashbsb_runs sweeps, got " . $ashbsb_status( $ashbsb_paused ) );
ashbsb_check( 'active' === $ashbsb_status( $ashbsb_heal ), "the healable past due is reactivated within $ashbsb_runs sweeps, got " . $ashbsb_status( $ashbsb_heal ) );
ashbsb_check( 1 === count( Subscription::get_fresh( $ashbsb_healthy->id() )->renewal_ids() ), "the healthy due one is renewed within $ashbsb_runs sweeps" );
ashbsb_check( 'past_due' === $ashbsb_status( $ashbsb_stuck[0] ) && 'past_due' === $ashbsb_status( $ashbsb_stuck[59] ), 'stuck past due ones stay past due' );
ashbsb_check( array() === Subscription::get_fresh( $ashbsb_failing[0]->id() )->renewal_ids(), 'failing ones made no renewal' );
echo "sweeps needed: $ashbsb_runs\n";

// Tidy up so later scripts' sweeps aren't slowed down by these.
foreach ( array_merge( $ashbsb_stuck, $ashbsb_failing ) as $s ) {
	Subscription::get_fresh( $s->id() )->move_to( 'cancelled' );
}

echo "OK sweep-fairness\n";
