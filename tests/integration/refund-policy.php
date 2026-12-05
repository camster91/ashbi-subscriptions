<?php
/**
 * Integration: what refunds do to a subscription, as the readme FAQ describes.
 * A full refund of the first order cancels the subscription; a partial refund doesn't;
 * refunding a renewal order never cancels the subscription.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Checkout\Starter;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Refund policy' );
$ashbsb_prod->set_regular_price( '20' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_make = static function () use ( $ashbsb_prod ): Subscription {
	$o    = wc_create_order( array( 'customer_id' => 1 ) );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '20' );
	$line->save();
	$o->set_payment_method( 'cheque' );
	$o->calculate_totals();
	$o->save();
	$sub = Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '+1 month', new DateTimeZone( 'UTC' ) ), 'T' );
	Subscription::fresh_order( $sub->id() )->update_status( 'processing' ); // Paid.
	return $sub;
};
$ashbsb_status = static fn( Subscription $s ): string => Subscription::get_fresh( $s->id() )->status();

// Full refund of the first order: cancelled, never billed again.
$ashbsb_full = $ashbsb_make();
$ashbsb_refund = wc_create_refund( array( 'order_id' => $ashbsb_full->id(), 'amount' => wc_get_order( $ashbsb_full->id() )->get_total(), 'reason' => 'test' ) );
ashbsb_check( ! is_wp_error( $ashbsb_refund ), 'full refund created' );
ashbsb_check( 'refunded' === wc_get_order( $ashbsb_full->id() )->get_status(), 'first order is refunded' );
ashbsb_check( 'cancelled' === $ashbsb_status( $ashbsb_full ), 'full refund of the first order cancels the subscription' );
ashbsb_check( null === Subscription::get_fresh( $ashbsb_full->id() )->next_payment(), 'no next payment after a full refund' );

// Partial refund of the first order: the subscription carries on.
$ashbsb_part = $ashbsb_make();
wc_create_refund( array( 'order_id' => $ashbsb_part->id(), 'amount' => '5', 'reason' => 'test' ) );
ashbsb_check( 'active' === $ashbsb_status( $ashbsb_part ), 'partial refund keeps the subscription active' );

// Refunding a renewal order in full: the subscription carries on.
$ashbsb_ren_sub = $ashbsb_make();
Subscription::get_fresh( $ashbsb_ren_sub->id() )->set_next_payment( new DateTimeImmutable( '-1 minute', new DateTimeZone( 'UTC' ) ) );
$ashbsb_ren = Runner::run( $ashbsb_ren_sub->id() );
ashbsb_check( $ashbsb_ren instanceof WC_Order, 'renewal made' );
$ashbsb_ren->payment_complete( 'paid' );
wc_create_refund( array( 'order_id' => $ashbsb_ren->get_id(), 'amount' => wc_get_order( $ashbsb_ren->get_id() )->get_total(), 'reason' => 'test' ) );
ashbsb_check( 'refunded' === wc_get_order( $ashbsb_ren->get_id() )->get_status(), 'renewal is refunded' );
ashbsb_check( 'active' === $ashbsb_status( $ashbsb_ren_sub ), 'refunding a renewal does not cancel the subscription' );
ashbsb_check( null === Starter::maybe_start( $ashbsb_ren->get_id() ), 'a renewal never starts a subscription' );

echo "OK refund-policy\n";
