<?php
/**
 * Integration: plan 6 review fixes — undo cancel restores the earlier state, resume never loses the pause, card change only to cards and drops the old mandate, skip holds the date while it writes.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Actions;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Mutex;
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
	return Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $when->format( 'j' ), $status, $when, 'T', 'trial' === $status ? $when : null );
};
foreach ( WC_Payment_Tokens::get_customer_tokens( $owner ) as $ashbsb_old ) {
	WC_Payment_Tokens::delete( $ashbsb_old->get_id() );
}
$fresh = static fn( Subscription $s ): Subscription => Subscription::get_fresh( $s->id() );


// I-1: keep after pause → back to paused with the same end date, never billed during the pause.
$p = $new();
Actions::apply( $fresh( $p ), $owner, 'pause', array( 'periods' => 3 ) );
$until = $fresh( $p )->pause_until();
Actions::apply( $fresh( $p ), $owner, 'cancel', array() );
ashbsb_check( '' === Actions::apply( $fresh( $p ), $owner, 'keep', array() ), 'keep after pause applied' );
ashbsb_check( 'paused' === $fresh( $p )->status() && $fresh( $p )->pause_until() == $until, 'keep after pause: paused again, got ' . $fresh( $p )->status() ); // phpcs:ignore Universal.Operators.StrictComparisons

// I-1: keep after past due → past due again (the unpaid order still shows its pay link).
$pd = $new( 'active', '-1 hour' );
$o  = wc_create_order( array( 'customer_id' => $owner ) );
$o->update_meta_data( Subscription::PARENT, (string) $pd->id() );
$o->set_status( 'pending' );
$o->save();
Runner::run( $pd->id() );
Actions::apply( $fresh( $pd ), $owner, 'cancel', array() );
Actions::apply( $fresh( $pd ), $owner, 'keep', array() );
ashbsb_check( 'past_due' === $fresh( $pd )->status(), 'keep after past due: past due again, got ' . $fresh( $pd )->status() );

// I-1: keep during a free trial → trial again.
$t = $new( 'trial', '+5 days' );
Actions::apply( $fresh( $t ), $owner, 'cancel', array() );
Actions::apply( $fresh( $t ), $owner, 'keep', array() );
ashbsb_check( 'trial' === $fresh( $t )->status(), 'keep in trial: trial again, got ' . $fresh( $t )->status() );

// I-2: resume while another request holds the subscription: still paused with its end date (auto-resume intact).
$r = $new();
Actions::apply( $fresh( $r ), $owner, 'pause', array( 'periods' => 1 ) );
$runtil = $fresh( $r )->pause_until();
Mutex::acquire( 'sub-' . $r->id(), 30, 0 );
ashbsb_check( '' !== Actions::apply( $fresh( $r ), $owner, 'resume', array() ), 'busy resume refused' );
Mutex::release( 'sub-' . $r->id() );
ashbsb_check( 'paused' === $fresh( $r )->status() && $fresh( $r )->pause_until() == $runtil, 'busy resume kept the pause end date' ); // phpcs:ignore Universal.Operators.StrictComparisons

// I-3: only Stripe card tokens are offered and accepted; the old mandate is dropped on change.
$s = $new( 'active', '+10 days', 'stripe_ashbsbtest' );
$po = wc_get_order( $s->id() );
WC_Stripe_Order_Helper::get_instance()->update_stripe_mandate_id( $po, 'mandate_acss' );
$po->save();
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
$sepa = $tok( $owner, 'stripe_sepa_debit', 'pm_sepa' );
$card = $tok( $owner, 'stripe', 'pm_visa' );
$ids  = array_map( static fn( $t ) => $t->get_id(), Actions::cards( $owner ) );
ashbsb_check( in_array( $card, $ids, true ) && ! in_array( $sepa, $ids, true ), 'only card tokens offered' );
ashbsb_check( '' !== Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => $sepa ) ), 'non-card Stripe token refused' );
ashbsb_check( '' === Actions::apply( $fresh( $s ), $owner, 'card', array( 'token' => $card ) ), 'card applied' );
ashbsb_check( '' === (string) WC_Stripe_Order_Helper::get_instance()->get_stripe_mandate_id( wc_get_order( $s->id() ) ), 'old mandate dropped' );

// I-4: a skip claims the date while it writes, so a renewal can't start for it in between; then gives it back.
$k     = $new();
$knext = $fresh( $k )->next_payment();
$seen  = null;
$spy   = static function ( $id ) use ( $k, $knext, &$seen ) {
	if ( (int) $id === $k->id() && null === $seen ) {
		$seen = RenewalLock::claimed( $k->id(), $knext );
	}
};
add_action( Subscription::CHANGED, $spy );
Actions::apply( $fresh( $k ), $owner, 'skip', array() );
remove_action( Subscription::CHANGED, $spy );
ashbsb_check( true === $seen, 'date held while the skip wrote' );
ashbsb_check( ! RenewalLock::claimed( $k->id(), $knext ), 'date given back after the skip' );

echo "OK account-fixes\n";
