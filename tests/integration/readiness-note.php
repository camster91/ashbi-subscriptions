<?php
/**
 * Integration: a renewal that should have been charged to a card but went out as an invoice says why, in an order note.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\RenewalFactory;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$GLOBALS['ashbsb_made'] = array();

ashbsb_use_test_bnpl();
add_filter( 'pre_wp_mail', '__return_true' );

$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Note test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_sub_for = static function ( string $method ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'note@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_note' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_note' );
	$o->calculate_totals();
	$o->save();
	$GLOBALS['ashbsb_made'][] = $o->get_id();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '+10 days', new DateTimeZone( 'UTC' ) ), 'T' );
};
$ashbsb_notes = static function ( WC_Order $order ): string {
	return implode( "\n", array_map( static fn( $n ) => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
};
$ashbsb_invoice = static function ( Subscription $sub ): WC_Order {
	$renewal = RenewalFactory::create( $sub, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	Runner::request_payment( $sub, $renewal );
	return wc_get_order( $renewal->get_id() );
};

// A card subscription with Stripe's saved cards off: invoiced, and the note says why.
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
Ashbsb_Test_Stripe_Gateway::$charged     = array();
$ashbsb_card = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_ren  = $ashbsb_invoice( $ashbsb_card );
$ashbsb_text = $ashbsb_notes( $ashbsb_ren );
ashbsb_check( array() === Ashbsb_Test_Stripe_Gateway::$charged, 'nothing charged with saved cards off' );
ashbsb_check( false !== strpos( $ashbsb_text, 'Renewal: payment requested from the customer by email.' ), 'the usual invoice note is still there' );
ashbsb_check( false !== strpos( $ashbsb_text, 'Sent as an invoice instead of charging the card:' ) && false !== stripos( $ashbsb_text, 'saved cards' ), 'the note explains the saved cards setting' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

// A cheque subscription is meant to be invoiced: no extra note.
$ashbsb_ren  = $ashbsb_invoice( $ashbsb_sub_for( 'cheque' ) );
$ashbsb_text = $ashbsb_notes( $ashbsb_ren );
ashbsb_check( false !== strpos( $ashbsb_text, 'Renewal: payment requested from the customer by email.' ), 'cheque: the usual invoice note' );
ashbsb_check( false === strpos( $ashbsb_text, 'instead of charging the card' ), 'cheque: no "instead of charging" note' );

// Klarna or Afterpay is meant to be invoiced: no "instead of charging the card" note either.
$ashbsb_ren  = $ashbsb_invoice( $ashbsb_sub_for( 'stripe_ashbsbbnpl' ) );
$ashbsb_text = $ashbsb_notes( $ashbsb_ren );
ashbsb_check( false !== strpos( $ashbsb_text, 'Renewal: payment requested from the customer by email.' ) && false === strpos( $ashbsb_text, 'instead of charging the card' ), 'pay-later: usual note only' );

// Leave nothing live behind: later scripts sweep every due subscription.
foreach ( $GLOBALS['ashbsb_made'] as $ashbsb_made_id ) {
	$ashbsb_made_sub = Subscription::get_fresh( (int) $ashbsb_made_id );
	if ( null !== $ashbsb_made_sub && ! \Ashbi\Subscriptions\Domain\Status::is_ended( $ashbsb_made_sub->status() ) ) {
		$ashbsb_made_sub->move_to( 'cancelled' );
	}
}

echo "Ready to renew: invoice note passed.\n";
