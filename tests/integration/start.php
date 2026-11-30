<?php
/**
 * Integration: a paid order with a subscription line becomes the subscription, exactly once.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Checkout\Starter;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_now  = new DateTimeImmutable( '2027-01-31 10:00:00', $ashbsb_utc );
$ashbsb_user = wp_insert_user( array( 'user_login' => 'start' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'start' . wp_rand() . '@example.com', 'role' => 'customer' ) );

$ashbsb_product = new WC_Product_Simple();
$ashbsb_product->set_name( 'Start test' );
$ashbsb_product->set_regular_price( '22' );
$ashbsb_product->set_virtual( true );
AdminFields::save_from( $ashbsb_product, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week', '1_month' ), 'ashbsb_discount' => '10' ) );
$ashbsb_product->save();

// An order as OrderCapture leaves it at checkout.
$ashbsb_order = static function ( ?string $frequency, int $trial = 0, int $customer = -1, string $status = 'pending' ) use ( $ashbsb_product, $ashbsb_user ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => -1 === $customer ? $ashbsb_user : $customer ) );
	$order->add_product( $ashbsb_product, 1 );
	if ( null !== $frequency ) {
		foreach ( $order->get_items() as $item ) {
			$item->update_meta_data( '_ashbsb_frequency', $frequency );
			$item->save();
		}
		$order->update_meta_data( '_ashbsb_checkout_terms', '$19.80 every 2 weeks until you cancel <b>&</b>' );
		$order->update_meta_data( '_ashbsb_checkout_trial', (string) $trial );
	}
	// Build the order without the paid hooks, so fixed-time cases control when the subscription starts.
	remove_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	$order->set_status( $status );
	$order->save();
	add_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	return $order;
};
$ashbsb_notes = static fn( int $id ): array => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
$ashbsb_count = static fn( int $id, string $text ): int => count( array_filter( $ashbsb_notes( $id ), static fn( $n ) => false !== strpos( $n, $text ) ) );

// Two weeks, from a fixed paid time.
$ashbsb_o   = $ashbsb_order( '2_week', 0, -1, 'processing' );
$ashbsb_sub = Starter::maybe_start( $ashbsb_o->get_id(), $ashbsb_now );
ashbsb_check( $ashbsb_sub instanceof Subscription, 'started' );
ashbsb_check( 'active' === $ashbsb_sub->status() && '2_week' === $ashbsb_sub->frequency()->key() && 31 === $ashbsb_sub->anchor_day(), 'active, 2 weeks, anchor 31' );
ashbsb_check( '2027-02-14 10:00:00' === $ashbsb_sub->next_payment()->format( 'Y-m-d H:i:s' ), 'next in two weeks' );
ashbsb_check( '$19.80 every 2 weeks until you cancel <b>&</b>' === $ashbsb_sub->terms(), 'terms are the ones agreed at checkout' );

// Monthly at month end.
$ashbsb_m = Starter::maybe_start( $ashbsb_order( '1_month', 0, -1, 'processing' )->get_id(), $ashbsb_now );
ashbsb_check( '2027-02-28 10:00:00' === $ashbsb_m->next_payment()->format( 'Y-m-d H:i:s' ), 'monthly lands on Feb 28' );

// Free trial.
$ashbsb_t = Starter::maybe_start( $ashbsb_order( '1_month', 14, -1, 'processing' )->get_id(), $ashbsb_now );
ashbsb_check( 'trial' === $ashbsb_t->status(), 'trial status' );
ashbsb_check( '2027-02-14 10:00:00' === $ashbsb_t->trial_end()->format( 'Y-m-d H:i:s' ) && '2027-02-14 10:00:00' === $ashbsb_t->next_payment()->format( 'Y-m-d H:i:s' ), 'trial ends and first renewal after 14 days' );

// Trial: the schedule follows the trial end, so the second charge is one full period after the first.
$ashbsb_t5 = Starter::maybe_start( $ashbsb_order( '1_month', 14, -1, 'processing' )->get_id(), new DateTimeImmutable( '2027-01-05 10:00:00', $ashbsb_utc ) );
ashbsb_check( 19 === $ashbsb_t5->anchor_day(), 'trial anchor is the trial end day, got ' . $ashbsb_t5->anchor_day() );
ashbsb_check( '2027-02-19 10:00:00' === $ashbsb_t5->frequency()->next( $ashbsb_t5->next_payment(), $ashbsb_t5->anchor_day() )->format( 'Y-m-d H:i:s' ), 'second charge a month after the first' );

// Review Focus 1: payment_complete and the status change in one request, plus a repeated webhook.
$ashbsb_p = $ashbsb_order( '2_week' );
$ashbsb_p->payment_complete( 'txn_1' );
wc_get_order( $ashbsb_p->get_id() )->update_status( 'completed' );
Starter::maybe_start( $ashbsb_p->get_id() );
ashbsb_check( Subscription::get( $ashbsb_p->get_id() ) instanceof Subscription, 'payment_complete started it' );
ashbsb_check( 1 === $ashbsb_count( $ashbsb_p->get_id(), 'Subscription started' ), 'started exactly once' );

// Review Focus 2: the product's plan changes before a manual payment arrives.
$ashbsb_late = $ashbsb_order( '2_week', 0, -1, 'on-hold' );
ashbsb_check( null === Subscription::get( $ashbsb_late->get_id() ), 'on-hold does not start' );
AdminFields::save_from( $ashbsb_product, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_discount' => '0' ) );
$ashbsb_product->save();
$ashbsb_late->update_status( 'processing' );
$ashbsb_late_sub = Subscription::get( $ashbsb_late->get_id() );
ashbsb_check( $ashbsb_late_sub && '2_week' === $ashbsb_late_sub->frequency()->key(), 'agreed frequency kept after the product changed' );

// Review Focus 3: no customer account.
$ashbsb_guest = $ashbsb_order( '2_week', 0, 0, 'processing' );
ashbsb_check( null === Starter::maybe_start( $ashbsb_guest->get_id() ) && null === Starter::maybe_start( $ashbsb_guest->get_id() ), 'guest order not started' );
ashbsb_check( 1 === $ashbsb_count( $ashbsb_guest->get_id(), 'no customer account' ), 'one explanatory note' );

// Not subscriptions.
$ashbsb_plain = $ashbsb_order( null, 0, -1, 'processing' );
ashbsb_check( null === Starter::maybe_start( $ashbsb_plain->get_id() ) && 0 === count( array_filter( $ashbsb_notes( $ashbsb_plain->get_id() ), static fn( $n ) => false !== stripos( $n, 'subscription' ) ) ), 'plain order untouched' );
$ashbsb_ren = $ashbsb_order( '2_week', 0, -1, 'pending' );
$ashbsb_ren->update_meta_data( Subscription::PARENT, $ashbsb_o->get_id() );
$ashbsb_ren->save();
$ashbsb_ren->update_status( 'processing' );
ashbsb_check( null === Subscription::get( $ashbsb_ren->get_id() ) && null === Starter::maybe_start( $ashbsb_ren->get_id() ), 'renewal order never starts a subscription' );
ashbsb_check( null === Starter::maybe_start( $ashbsb_order( '2_week' )->get_id() ), 'pending order not started' );
ashbsb_check( null === Starter::maybe_start( 999999999 ), 'missing order' );

// Cancelling or refunding the first order ends the subscription.
foreach ( array( 'cancelled', 'refunded' ) as $ashbsb_end ) {
	$ashbsb_e = $ashbsb_order( '2_week' );
	$ashbsb_e->update_status( 'processing' );
	ashbsb_check( 'active' === Subscription::get( $ashbsb_e->get_id() )->status(), "$ashbsb_end case: active first" );
	wc_get_order( $ashbsb_e->get_id() )->update_status( $ashbsb_end );
	ashbsb_check( 'cancelled' === Subscription::get( $ashbsb_e->get_id() )->status(), "first order $ashbsb_end: subscription cancelled" );
}

// Another plugin's hook throwing while the subscription starts must not break the payment response.
$ashbsb_boom_order = $ashbsb_order( '2_week', 0, -1, 'processing' );
$ashbsb_boom       = static function () {
	static $ashbsb_fired = false;
	if ( ! $ashbsb_fired ) {
		$ashbsb_fired = true;
		throw new InvalidArgumentException( 'boom from another plugin' );
	}
};
add_action( 'woocommerce_order_note_added', $ashbsb_boom );
$ashbsb_threw = false;
try {
	Starter::maybe_start( $ashbsb_boom_order->get_id() );
} catch ( Throwable $e ) {
	$ashbsb_threw = true;
}
remove_action( 'woocommerce_order_note_added', $ashbsb_boom );
ashbsb_check( ! $ashbsb_threw, 'errors while starting are caught' );
ashbsb_check( 1 === $ashbsb_count( $ashbsb_boom_order->get_id(), 'could not be started' ), 'the owner gets a note' );

// Terms shown on the order details page, escaped.
ob_start();
do_action( 'woocommerce_order_details_after_order_table', wc_get_order( $ashbsb_o->get_id() ) );
$ashbsb_html = (string) ob_get_clean();
ashbsb_check( false !== strpos( $ashbsb_html, 'every 2 weeks until you cancel &lt;b&gt;&amp;&lt;/b&gt;' ), 'order details show escaped terms: ' . $ashbsb_html );

echo "OK start\n";
