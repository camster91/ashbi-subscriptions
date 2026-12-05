<?php
/**
 * Integration: a free trial that ends while another request holds the subscription's status lock.
 * The renewal is made and charged, but the "trial → active" change can't be written at that moment.
 * The subscription must not stay labelled "Free trial" (and, from trial, it couldn't go past due
 * if the payment failed): the change is retried in a few minutes, and the hourly sweep finishes it.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Trial lost lock' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();

$ashbsb_o = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_o->set_billing_email( 'trial@example.com' );
$ashbsb_o->set_payment_method( 'cheque' );
$ashbsb_line = $ashbsb_o->get_item( $ashbsb_o->add_product( $ashbsb_prod, 1, array( 'subtotal' => 0, 'total' => 0 ) ) );
$ashbsb_line->update_meta_data( '_ashbsb_frequency', '1_month' );
$ashbsb_line->update_meta_data( '_ashbsb_unit_price', '10' );
$ashbsb_line->save();
$ashbsb_o->calculate_totals();
$ashbsb_o->save();
$ashbsb_end = new DateTimeImmutable( '-1 hour', $ashbsb_utc );
$ashbsb_sub = Subscription::start( $ashbsb_o, Frequency::from( 'month', 1 ), (int) $ashbsb_end->format( 'j' ), 'trial', $ashbsb_end, 'T', $ashbsb_end );
$ashbsb_id  = $ashbsb_sub->id();

// Another request holds the status lock while the trial-end renewal runs.
$ashbsb_mutex = Mutex::name( 'sub-' . $ashbsb_id );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $ashbsb_mutex, time() . ':other' ) ); // phpcs:ignore WordPress.DB
$ashbsb_ren = Runner::run( $ashbsb_id );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $ashbsb_mutex ) ); // phpcs:ignore WordPress.DB

ashbsb_check( $ashbsb_ren instanceof WC_Order, 'the trial-end renewal was made' );
ashbsb_check( 'trial' === Subscription::get_fresh( $ashbsb_id )->status(), 'setup: the status change was blocked by the busy lock' );
$ashbsb_job = Schedule::next_job( $ashbsb_id );
ashbsb_check( null !== $ashbsb_job && $ashbsb_job <= time() + 10 * MINUTE_IN_SECONDS, 'a retry is queued within minutes, next job at ' . ( null === $ashbsb_job ? 'none' : gmdate( 'c', $ashbsb_job ) ) );

// That retry (or, if it's lost too, the hourly sweep) finishes the change, without a second renewal.
ashbsb_check( null === Runner::run( $ashbsb_id ), 'the retry makes no second renewal' );
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_id )->status(), 'the retry ends the trial, got ' . Subscription::get_fresh( $ashbsb_id )->status() );
ashbsb_check( 1 === count( Subscription::get_fresh( $ashbsb_id )->renewal_ids() ), 'one renewal' );

// Same race, but the retry job is lost: the hourly sweep finishes it.
$ashbsb_o2 = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_o2->set_payment_method( 'cheque' );
$ashbsb_l2 = $ashbsb_o2->get_item( $ashbsb_o2->add_product( $ashbsb_prod, 1, array( 'subtotal' => 0, 'total' => 0 ) ) );
$ashbsb_l2->update_meta_data( '_ashbsb_frequency', '1_month' );
$ashbsb_l2->update_meta_data( '_ashbsb_unit_price', '10' );
$ashbsb_l2->save();
$ashbsb_o2->calculate_totals();
$ashbsb_o2->save();
$ashbsb_sub2 = Subscription::start( $ashbsb_o2, Frequency::from( 'month', 1 ), (int) $ashbsb_end->format( 'j' ), 'trial', $ashbsb_end, 'T', $ashbsb_end );
$ashbsb_mutex2 = Mutex::name( 'sub-' . $ashbsb_sub2->id() );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $ashbsb_mutex2, time() . ':other' ) ); // phpcs:ignore WordPress.DB
ashbsb_check( Runner::run( $ashbsb_sub2->id() ) instanceof WC_Order, 'second: renewal made' );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $ashbsb_mutex2 ) ); // phpcs:ignore WordPress.DB
as_unschedule_all_actions( 'ashbsb_renew', array( $ashbsb_sub2->id() ), 'ashbsb' );
for ( $i = 0; $i < 10 && 'trial' === Subscription::get_fresh( $ashbsb_sub2->id() )->status(); $i++ ) {
	Runner::sweep();
}
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_sub2->id() )->status(), 'the sweep ends a trial whose renewal was made, got ' . Subscription::get_fresh( $ashbsb_sub2->id() )->status() );
ashbsb_check( 1 === count( Subscription::get_fresh( $ashbsb_sub2->id() )->renewal_ids() ), 'second: one renewal' );

echo "OK trial-lost-mutex\n";
