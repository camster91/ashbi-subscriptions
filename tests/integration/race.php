<?php
/**
 * Integration: two requests touching the same subscription at once (real separate processes).
 * One holds an order object loaded before the other one wrote; the lock must still see the write.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Checkout\Starter;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_user = wp_insert_user( array( 'user_login' => 'race' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'race' . wp_rand() . '@example.com', 'role' => 'customer' ) );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Race' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->save();

$ashbsb_paid_order = static function () use ( $ashbsb_user, $ashbsb_prod ): int {
	$o = wc_create_order( array( 'customer_id' => $ashbsb_user ) );
	$o->add_product( $ashbsb_prod, 1 );
	foreach ( $o->get_items() as $i ) {
		$i->update_meta_data( '_ashbsb_frequency', '2_week' );
		$i->save();
	}
	$o->update_meta_data( '_ashbsb_checkout_terms', 'T' );
	$o->update_meta_data( '_ashbsb_checkout_trial', '0' );
	remove_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	$o->set_status( 'processing' );
	$o->save();
	add_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	return $o->get_id();
};
$ashbsb_started = static fn( int $id ): int => count( array_filter( wc_get_order_notes( array( 'order_id' => $id ) ), static fn( $n ) => false !== strpos( $n->content, 'Subscription started' ) ) );

// A payment webhook (this process) loaded the order; the checkout return (other process) starts it first.
$ashbsb_id = $ashbsb_paid_order();
wc_get_order( $ashbsb_id ); // This request now holds a copy from before the other request's write.
$ashbsb_out = ashbsb_other_process( 'echo \Ashbi\Subscriptions\Checkout\Starter::maybe_start( ' . $ashbsb_id . ' ) ? "A:started" : "A:null";' );
ashbsb_check( false !== strpos( $ashbsb_out, 'A:started' ), 'other process started it: ' . $ashbsb_out );
ashbsb_check( Starter::maybe_start( $ashbsb_id ) instanceof Subscription, 'this process gets the same subscription' );
ashbsb_check( 1 === $ashbsb_started( $ashbsb_id ), 'started exactly once across two requests, got ' . $ashbsb_started( $ashbsb_id ) );

// The customer cancels (other process) while this request holds the subscription loaded earlier.
$ashbsb_id2 = $ashbsb_paid_order();
Starter::maybe_start( $ashbsb_id2 );
$ashbsb_held = Subscription::get( $ashbsb_id2 );
ashbsb_check( 'active' === $ashbsb_held->status(), 'this request sees active' );
$ashbsb_out = ashbsb_other_process( 'echo \Ashbi\Subscriptions\Subscription::get( ' . $ashbsb_id2 . ' )->move_to( "cancelled", "customer" ) ? "A:cancelled" : "A:refused";' );
ashbsb_check( false !== strpos( $ashbsb_out, 'A:cancelled' ), 'other process cancelled: ' . $ashbsb_out );
ashbsb_check( ! $ashbsb_held->move_to( 'paused', 'stale admin save' ), 'the stale request cannot overwrite the cancel' );
$ashbsb_db = ashbsb_other_process( 'echo "S:" . \Ashbi\Subscriptions\Subscription::get( ' . $ashbsb_id2 . ' )->status();' );
ashbsb_check( false !== strpos( $ashbsb_db, 'S:cancelled' ), 'saved status is still cancelled: ' . $ashbsb_db );

echo "OK race\n";
