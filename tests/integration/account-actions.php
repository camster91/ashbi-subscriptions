<?php
/**
 * Integration: what a customer can change from My Account, and that nobody else can.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Actions;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\RenewalLock;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_use_test_stripe();
add_filter( 'pre_wp_mail', '__return_true' );
$utc   = new DateTimeZone( 'UTC' );
$owner = (int) ( get_user_by( 'login', 'ashbsb_owner' ) ? get_user_by( 'login', 'ashbsb_owner' )->ID : wp_create_user( 'ashbsb_owner', wp_generate_password(), 'owner@example.com' ) );
$other = (int) ( get_user_by( 'login', 'ashbsb_other' ) ? get_user_by( 'login', 'ashbsb_other' )->ID : wp_create_user( 'ashbsb_other', wp_generate_password(), 'other@example.com' ) );
$prod  = new WC_Product_Simple();
$prod->set_name( 'Account test' );
$prod->set_regular_price( '12' );
$prod->set_virtual( true );
$prod->save();
$new = static function ( string $status = 'active', string $next = '+10 days', string $method = 'cod' ) use ( $prod, $owner, $utc ): Subscription {
	$o = wc_create_order( array( 'customer_id' => $owner ) );
	$o->set_billing_email( 'owner@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_acct' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_first' );
	$o->calculate_totals();
	$o->save();
	$when = new DateTimeImmutable( $next, $utc );
	return Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $when->format( 'j' ), $status, $when, 'T' );
};
foreach ( WC_Payment_Tokens::get_customer_tokens( $owner ) as $ashbsb_old ) {
	WC_Payment_Tokens::delete( $ashbsb_old->get_id() );
}
$fresh = static fn( Subscription $s ): Subscription => Subscription::get_fresh( $s->id() );

// Listing: newest first, only the customer's own.
$a = $new();
$b = $new();
$ids = array_map( static fn( Subscription $s ): int => $s->id(), Subscription::for_customer( $owner ) );
ashbsb_check( array_slice( $ids, 0, 2 ) === array( $b->id(), $a->id() ), 'own subscriptions, newest first' );
ashbsb_check( array() === array_filter( Subscription::for_customer( $other ), static fn( $s ) => in_array( $s->id(), array( $a->id(), $b->id() ), true ) ), 'another customer sees none of them' );
ashbsb_check( array() === Subscription::for_customer( 0 ), 'guests see none' );

// Review Focus 1: another customer can change nothing.
foreach ( array( 'skip', 'pause', 'cancel' ) as $act ) {
	ashbsb_check( '' !== Actions::apply( $fresh( $a ), $other, $act, array( 'periods' => 1 ) ), "other user: $act refused" );
	ashbsb_check( '' !== Actions::apply( $fresh( $a ), 0, $act, array( 'periods' => 1 ) ), "guest: $act refused" );
}
ashbsb_check( 'active' === $fresh( $a )->status(), 'other users changed nothing' );

// Skip: one period later.
$next = $fresh( $a )->next_payment();
ashbsb_check( '' === Actions::apply( $fresh( $a ), $owner, 'skip', array() ), 'skip applied' );
ashbsb_check( $fresh( $a )->next_payment() == $a->frequency()->next( $next, $a->anchor_day() ), 'skip moved one period' ); // phpcs:ignore Universal.Operators.StrictComparisons

// Review Focus 3: no skip or pause once billing for that date has started or is due.
$due = $new( 'active', '-1 hour' );
ashbsb_check( '' !== Actions::apply( $fresh( $due ), $owner, 'skip', array() ), 'skip refused when due now' );
$billed = $new();
RenewalLock::take( $billed->id(), $billed->next_payment() );
$r = wc_create_order( array( 'customer_id' => $owner ) );
$r->update_meta_data( Subscription::PARENT, (string) $billed->id() );
$r->save();
RenewalLock::attach_order( $billed->id(), $billed->next_payment(), $r->get_id() );
ashbsb_check( '' !== Actions::apply( $fresh( $billed ), $owner, 'skip', array() ), 'skip refused when the renewal exists' );
ashbsb_check( '' !== Actions::apply( $fresh( $billed ), $owner, 'pause', array( 'periods' => 1 ) ), 'pause refused when the renewal exists' );

// Pause 2 periods: until = the first billing date after two skipped ones; status paused.
$p     = $new();
$pnext = $fresh( $p )->next_payment();
ashbsb_check( '' !== Actions::apply( $fresh( $p ), $owner, 'pause', array( 'periods' => 4 ) ), 'pause over 3 periods refused' );
ashbsb_check( '' !== Actions::apply( $fresh( $p ), $owner, 'pause', array( 'periods' => 0 ) ), 'pause 0 periods refused' );
ashbsb_check( '' === Actions::apply( $fresh( $p ), $owner, 'pause', array( 'periods' => 2 ) ), 'pause applied' );
$until = $p->frequency()->next( $p->frequency()->next( $pnext, $p->anchor_day() ), $p->anchor_day() );
ashbsb_check( 'paused' === $fresh( $p )->status() && $fresh( $p )->pause_until() == $until, 'paused until the third date' ); // phpcs:ignore Universal.Operators.StrictComparisons
ashbsb_check( in_array( 'resume', Actions::available( $fresh( $p ) ), true ) && ! in_array( 'skip', Actions::available( $fresh( $p ) ), true ), 'paused offers resume, not skip' );

// Resume.
ashbsb_check( '' === Actions::apply( $fresh( $p ), $owner, 'resume', array() ), 'resume applied' );
ashbsb_check( 'active' === $fresh( $p )->status() && null === $fresh( $p )->pause_until(), 'active, no pause date' );

// Cancel with a reason: pending cancel, reason saved, then undo.
$c = $new();
ashbsb_check( '' === Actions::apply( $fresh( $c ), $owner, 'cancel', array( 'reason' => "Too much <b>coffee</b>\n" ) ), 'cancel applied' );
ashbsb_check( 'pending_cancel' === $fresh( $c )->status(), 'ends at period end' );
ashbsb_check( 'Too much coffee' === $fresh( $c )->order()->get_meta( Actions::REASON ), 'reason saved, cleaned: ' . $fresh( $c )->order()->get_meta( Actions::REASON ) );
ashbsb_check( array( 'keep' ) === array_values( array_diff( Actions::available( $fresh( $c ) ), array( 'card' ) ) ), 'pending cancel offers only keep' );
ashbsb_check( '' === Actions::apply( $fresh( $c ), $owner, 'keep', array() ) && 'active' === $fresh( $c )->status(), 'keep undoes the cancel' );

// Review Focus 4: past due offers pay and cancel only; ended offers nothing.
$pd = $new( 'active', '-1 hour' );
$o  = wc_create_order( array( 'customer_id' => $owner ) );
$o->update_meta_data( Subscription::PARENT, (string) $pd->id() );
$o->set_status( 'pending' );
$o->save();
Runner::run( $pd->id() );
ashbsb_check( 'past_due' === $fresh( $pd )->status(), 'set up past due' );
ashbsb_check( array( 'pay', 'cancel' ) === array_values( array_intersect( array( 'pay', 'cancel' ), Actions::available( $fresh( $pd ) ) ) ) && ! in_array( 'skip', Actions::available( $fresh( $pd ) ), true ) && ! in_array( 'pause', Actions::available( $fresh( $pd ) ), true ), 'past due: pay and cancel' );
$fresh( $pd )->move_to( 'cancelled' );
ashbsb_check( array() === Actions::available( $fresh( $pd ) ), 'ended: nothing' );
ashbsb_check( '' !== Actions::apply( $fresh( $pd ), $owner, 'keep', array() ), 'ended: keep refused' );

// Review Focus 5: card change only to the customer's own Stripe token.
$s = $new( 'active', '+10 days', 'stripe_ashbsbtest' );
ashbsb_check( in_array( 'card', Actions::available( $fresh( $s ) ), true ) && ! in_array( 'card', Actions::available( $fresh( $a ) ), true ), 'card offered for Stripe only' );
$tok = static function ( int $user, string $gateway, string $value ): int {
	$t = new WC_Payment_Token_CC();
	$t->set_token( $value );
	$t->set_gateway_id( $gateway );
	$t->set_card_type( 'visa' );
	$t->set_last4( '4242' );
	$t->set_expiry_month( '12' );
	$t->set_expiry_year( '2030' );
	$t->set_user_id( $user );
	$t->save();
	return $t->get_id();
};
$mine   = $tok( $owner, 'stripe', 'pm_new_card' );
$theirs = $tok( $other, 'stripe', 'pm_not_yours' );
$cod    = $tok( $owner, 'cod', 'not_stripe' );
ashbsb_check( '' !== Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => $theirs ) ), 'another customer\'s card refused' );
ashbsb_check( '' !== Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => $cod ) ), 'non-Stripe token refused' );
ashbsb_check( '' !== Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => 999999 ) ), 'missing token refused' );
ashbsb_check( 'pm_first' === WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( wc_get_order( $s->id() ) ), 'card unchanged so far' );
ashbsb_check( '' === Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => $mine ) ), 'own card applied' );
ashbsb_check( 'pm_new_card' === WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( wc_get_order( $s->id() ) ), 'renewals now use the new card' );
ashbsb_check( '' !== Actions::apply( $fresh( $s ), $owner, 'nonsense', array() ), 'unknown action refused' );

echo "OK account-actions\n";
