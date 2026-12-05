<?php
/**
 * Integration: a subscription stored on a parent WooCommerce order.
 *
 * Run: wp eval-file wp-content/plugins/ashbi-subscriptions/tests/integration/subscription.php
 * CI runs this with HPOS on and off.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc   = new DateTimeZone( 'UTC' );
$ashbsb_d     = static fn( string $s ): DateTimeImmutable => new DateTimeImmutable( $s, $ashbsb_utc );
$ashbsb_month = Frequency::from( 'month', 1 );
$ashbsb_new   = static function ( string $status, ?string $next ) use ( $ashbsb_month, $ashbsb_d ): Subscription {
	return Subscription::start( wc_create_order( array( 'customer_id' => 7 ) ), $ashbsb_month, 31, $status, $next ? $ashbsb_d( $next ) : null, 'test' );
};
$ashbsb_throws = static function ( callable $fn ): bool {
	try {
		$fn();
	} catch ( InvalidArgumentException $e ) {
		return true;
	}
	return false;
};

// Round trip.
$ashbsb_order = wc_create_order( array( 'customer_id' => 7 ) );
$ashbsb_terms = '$19.80 every month until you cancel';
$ashbsb_sub   = Subscription::start( $ashbsb_order, $ashbsb_month, 31, 'active', $ashbsb_d( '2027-01-31 10:00:00' ), $ashbsb_terms );
$ashbsb_id    = $ashbsb_order->get_id();
$ashbsb_got   = Subscription::get( $ashbsb_id );
ashbsb_check( null !== $ashbsb_got, 'get() finds the subscription' );
ashbsb_check( $ashbsb_id === $ashbsb_got->id(), 'same id' );
ashbsb_check( '1_month' === $ashbsb_got->frequency()->key(), 'frequency round trip' );
ashbsb_check( 31 === $ashbsb_got->anchor_day(), 'anchor round trip' );
ashbsb_check( 'active' === $ashbsb_got->status(), 'status round trip' );
ashbsb_check( '2027-01-31 10:00:00' === $ashbsb_got->next_payment()->format( 'Y-m-d H:i:s' ) && 'UTC' === $ashbsb_got->next_payment()->getTimezone()->getName(), 'next payment round trip in UTC' );
ashbsb_check( $ashbsb_terms === $ashbsb_got->terms(), 'terms round trip' );
ashbsb_check( null === $ashbsb_got->trial_end() && null === $ashbsb_got->pause_until(), 'empty dates are null' );
ashbsb_check( '' !== (string) wc_get_order( $ashbsb_id )->get_meta( Subscription::TERMS_AT ), 'terms acceptance time saved' );

// A non-UTC next date is stored as UTC.
$ashbsb_tz = Subscription::start( wc_create_order(), $ashbsb_month, 1, 'trial', new DateTimeImmutable( '2027-01-31 20:00:00', new DateTimeZone( 'America/Toronto' ) ), 't', $ashbsb_d( '2027-01-15 00:00:00' ) );
ashbsb_check( '2027-02-01 01:00:00' === wc_get_order( $ashbsb_tz->id() )->get_meta( Subscription::NEXT ), 'stored in UTC' );
ashbsb_check( '2027-01-15 00:00:00' === Subscription::get( $ashbsb_tz->id() )->trial_end()->format( 'Y-m-d H:i:s' ), 'trial end round trip' );

// start() refuses bad input.
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( wc_create_order(), $ashbsb_month, 31, 'bogus', null, 't' ) ), 'bogus status refused' );
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( wc_create_order(), $ashbsb_month, 31, 'cancelled', null, 't' ) ), 'ended status refused' );
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( wc_create_order(), $ashbsb_month, 0, 'active', null, 't' ) ), 'anchor 0 refused' );
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( wc_create_order(), $ashbsb_month, 32, 'active', null, 't' ) ), 'anchor 32 refused' );
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( wc_get_order( $ashbsb_id ), $ashbsb_month, 31, 'active', null, 't' ) ), 'second start refused' );

// A stale copy of the order cannot start it a second time (webhook and thank-you page racing).
$ashbsb_fresh = wc_create_order();
$ashbsb_copy  = wc_get_order( $ashbsb_fresh->get_id() );
Subscription::start( $ashbsb_fresh, $ashbsb_month, 1, 'active', null, 'first' );
Subscription::get( $ashbsb_fresh->get_id() )->move_to( 'cancelled' );
ashbsb_check( $ashbsb_throws( fn() => Subscription::start( $ashbsb_copy, $ashbsb_month, 1, 'active', null, 'second' ) ), 'stale copy cannot restart' );
ashbsb_check( 'cancelled' === Subscription::get( $ashbsb_fresh->get_id() )->status(), 'cancel survives a stale start' );

// Plain order.
ashbsb_check( null === Subscription::get( wc_create_order()->get_id() ), 'plain order is not a subscription' );
ashbsb_check( null === Subscription::get( 999999999 ), 'missing order is null' );

// Moves.
ashbsb_check( $ashbsb_got->move_to( 'paused' ), 'active -> paused' );
ashbsb_check( ! $ashbsb_got->move_to( 'past_due' ), 'paused -> past_due refused' );
ashbsb_check( 'paused' === Subscription::get( $ashbsb_id )->status(), 'still paused' );
$ashbsb_notes = implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $ashbsb_id ) ), 'content' ) );
ashbsb_check( false !== strpos( $ashbsb_notes, 'Active → Paused' ), 'move noted on the order, in words' );
ashbsb_check( false !== strpos( $ashbsb_notes, 'Subscription started: ' . $ashbsb_terms ), 'start noted on the order' );
ashbsb_check( $ashbsb_got->move_to( 'cancelled', 'Customer asked' ), 'paused -> cancelled' );
ashbsb_check( ! $ashbsb_got->move_to( 'active' ), 'cancelled never restarts' );
ashbsb_check( 'cancelled' === Subscription::get( $ashbsb_id )->status(), 'still cancelled' );

// Stale object: re-read guard.
$ashbsb_stale = $ashbsb_new( 'active', '2027-01-01 00:00:00' );
$ashbsb_a     = Subscription::get( $ashbsb_stale->id() );
$ashbsb_b     = Subscription::get( $ashbsb_stale->id() );
ashbsb_check( $ashbsb_a->move_to( 'cancelled' ), 'a cancels' );
ashbsb_check( ! $ashbsb_b->move_to( 'active' ), 'stale b cannot reactivate' );
ashbsb_check( ! $ashbsb_b->move_to( 'paused' ), 'stale b cannot pause' );
ashbsb_check( 'cancelled' === $ashbsb_b->status(), 'stale b now reports cancelled' );

// Another request is changing this subscription right now: wait, then give up without changing anything.
$ashbsb_busy = $ashbsb_new( 'active', '2027-01-01 00:00:00' );
\Ashbi\Subscriptions\Mutex::acquire( 'sub-' . $ashbsb_busy->id(), 30, 0 );
ashbsb_check( ! $ashbsb_busy->move_to( 'paused' ), 'move refused while another request holds the subscription' );
ashbsb_check( 'active' === Subscription::get( $ashbsb_busy->id() )->status(), 'status unchanged while busy' );
\Ashbi\Subscriptions\Mutex::release( 'sub-' . $ashbsb_busy->id() );
ashbsb_check( $ashbsb_busy->move_to( 'paused' ), 'move works once free' );

// Setters.
$ashbsb_set = $ashbsb_new( 'active', '2027-01-01 00:00:00' );
$ashbsb_set->set_next_payment( $ashbsb_d( '2027-02-01 00:00:00' ) );
$ashbsb_set->set_pause_until( $ashbsb_d( '2027-03-01 00:00:00' ) );
ashbsb_check( '2027-02-01 00:00:00' === Subscription::get( $ashbsb_set->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'next payment updated' );
ashbsb_check( '2027-03-01 00:00:00' === Subscription::get( $ashbsb_set->id() )->pause_until()->format( 'Y-m-d H:i:s' ), 'pause until updated' );
$ashbsb_set->set_pause_until( null );
ashbsb_check( null === Subscription::get( $ashbsb_set->id() )->pause_until(), 'pause until cleared' );

// Due.
$ashbsb_due_a = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_due_b = $ashbsb_new( 'past_due', '2027-01-30 10:00:00' );
$ashbsb_due_f = $ashbsb_new( 'trial', '2027-01-29 10:00:00' );
$ashbsb_due_c = $ashbsb_new( 'active', '2027-01-31 10:00:00' );
$ashbsb_due_c->move_to( 'paused' );
$ashbsb_due_d = $ashbsb_new( 'active', '2027-01-29 10:00:00' );
$ashbsb_due_d->move_to( 'cancelled' );
$ashbsb_due_e = $ashbsb_new( 'active', '2027-03-01 10:00:00' );
$ashbsb_due   = array_map( fn( Subscription $s ) => $s->id(), Subscription::due( $ashbsb_d( '2027-02-01 00:00:00' ), 500 ) );
ashbsb_check( in_array( $ashbsb_due_a->id(), $ashbsb_due, true ), 'due includes active' );
ashbsb_check( ! in_array( $ashbsb_due_b->id(), $ashbsb_due, true ), 'due excludes past_due (no more charges until paid)' );
ashbsb_check( ! in_array( $ashbsb_due_c->id(), $ashbsb_due, true ), 'due excludes paused' );
ashbsb_check( ! in_array( $ashbsb_due_d->id(), $ashbsb_due, true ), 'due excludes cancelled' );
ashbsb_check( ! in_array( $ashbsb_due_e->id(), $ashbsb_due, true ), 'due excludes future' );
ashbsb_check( in_array( $ashbsb_due_f->id(), $ashbsb_due, true ) && array_search( $ashbsb_due_f->id(), $ashbsb_due, true ) < array_search( $ashbsb_due_a->id(), $ashbsb_due, true ), 'due oldest first' );
ashbsb_check( 1 === count( Subscription::due( $ashbsb_d( '2027-02-01 00:00:00' ), 1 ) ), 'due respects limit' );

// Renewals.
$ashbsb_parent  = $ashbsb_new( 'active', '2027-01-01 00:00:00' );
$ashbsb_renewal = wc_create_order();
$ashbsb_renewal->update_meta_data( Subscription::PARENT, $ashbsb_parent->id() );
$ashbsb_renewal->save();
ashbsb_check( array( $ashbsb_renewal->get_id() ) === $ashbsb_parent->renewal_ids(), 'only its own renewal listed, got ' . implode( ',', $ashbsb_parent->renewal_ids() ) );
ashbsb_check( null === Subscription::get( $ashbsb_renewal->get_id() ), 'renewal is not a subscription' );

// Terms are stored as data, byte for byte.
$ashbsb_evil = "<script>alert(1)</script> '; DROP TABLE wp_posts; -- \"quoted\" & more";
$ashbsb_ev   = Subscription::start( wc_create_order(), $ashbsb_month, 1, 'active', null, $ashbsb_evil );
ashbsb_check( $ashbsb_evil === Subscription::get( $ashbsb_ev->id() )->terms(), 'terms stored byte for byte' );

echo "OK subscription\n";
