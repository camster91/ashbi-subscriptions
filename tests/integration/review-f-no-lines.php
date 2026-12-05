<?php
/**
 * Integration (review M3): a subscription whose subscription items were edited off its first order can't be
 * renewed. The store is told once, in plain words, instead of an order note every hour.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'No lines test' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();

// The store edited the first order: its only item is no longer a subscription item.
$ashbsb_o = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_o->set_billing_email( 'nolines@example.com' );
$ashbsb_o->set_payment_method( 'cheque' );
$ashbsb_o->add_product( $ashbsb_prod, 1 );
$ashbsb_o->calculate_totals();
$ashbsb_o->save();
$ashbsb_sub = Subscription::start( $ashbsb_o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) ), 'T' );
$ashbsb_id  = $ashbsb_sub->id();

$ashbsb_notes = static fn(): array => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $ashbsb_id ) ), 'content' );
$ashbsb_about = static fn(): array => array_values( array_filter( $ashbsb_notes(), static fn( $n ) => false !== stripos( $n, 'renew' ) && ( false !== stripos( $n, 'no subscription items' ) || false !== stripos( $n, 'could not be completed' ) ) ) );

// The renewal job and several hourly checks.
Runner::run( $ashbsb_id );
Runner::run( $ashbsb_id );
Runner::run( $ashbsb_id );
$ashbsb_found = $ashbsb_about();
ashbsb_check( 1 === count( $ashbsb_found ), 'told once, got ' . count( $ashbsb_found ) . ': ' . wp_json_encode( $ashbsb_found ) );
ashbsb_check( false !== stripos( $ashbsb_found[0], 'no subscription items' ), 'says what is wrong: ' . $ashbsb_found[0] );
ashbsb_check( array() === Subscription::get_fresh( $ashbsb_id )->renewal_ids(), 'no renewal order made' );

// Once the item is back, renewals carry on and a later problem is reported again.
foreach ( wc_get_order( $ashbsb_id )->get_items() as $ashbsb_item ) {
	$ashbsb_item->update_meta_data( '_ashbsb_frequency', '1_month' );
	$ashbsb_item->update_meta_data( '_ashbsb_unit_price', '10' );
	$ashbsb_item->save();
}
ashbsb_check( Runner::run( $ashbsb_id ) instanceof WC_Order, 'renews again once the item is back' );

echo "OK review-f-no-lines\n";
