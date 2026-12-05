<?php
/**
 * Integration (review M1): the billing day of the month follows the store's time zone, not UTC. A customer in
 * Toronto who subscribes at 9pm on the 31st is billed on the last day of each month, not on the 1st.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\OrderBox;
use Ashbi\Subscriptions\Checkout\Starter;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_utc     = new DateTimeZone( 'UTC' );
$ashbsb_old_tz  = get_option( 'timezone_string' );
$ashbsb_old_off = get_option( 'gmt_offset' );
update_option( 'timezone_string', 'America/Toronto' );
$ashbsb_local = static fn( DateTimeImmutable $d ): string => $d->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' );

try {
	$ashbsb_prod = new WC_Product_Simple();
	$ashbsb_prod->set_name( 'Time zone test' );
	$ashbsb_prod->set_regular_price( '10' );
	$ashbsb_prod->set_virtual( true );
	$ashbsb_prod->save();

	// Paid at 21:00 on 31 January in Toronto, which is already 1 February in UTC.
	$ashbsb_o = wc_create_order( array( 'customer_id' => 1 ) );
	$ashbsb_o->set_billing_email( 'tz@example.com' );
	$ashbsb_o->set_payment_method( 'cheque' );
	$ashbsb_line = $ashbsb_o->get_item( $ashbsb_o->add_product( $ashbsb_prod, 1 ) );
	$ashbsb_line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$ashbsb_line->save();
	$ashbsb_o->update_meta_data( '_ashbsb_checkout_trial', '0' );
	$ashbsb_o->update_meta_data( '_ashbsb_checkout_terms', 'T' );
	remove_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	$ashbsb_o->set_status( 'processing' );
	$ashbsb_o->save();
	add_action( 'woocommerce_order_status_processing', array( Starter::class, 'on_paid' ) );
	$ashbsb_paid = new DateTimeImmutable( '2027-02-01 02:00:00', $ashbsb_utc );
	ashbsb_check( '2027-01-31 21:00' === $ashbsb_local( $ashbsb_paid ), 'setup: paid on the 31st, store time' );

	$ashbsb_sub = Starter::maybe_start( $ashbsb_o->get_id(), $ashbsb_paid );
	ashbsb_check( $ashbsb_sub instanceof Subscription, 'started' );
	ashbsb_check( 31 === $ashbsb_sub->anchor_day(), 'billing day is the 31st (store time), got ' . $ashbsb_sub->anchor_day() );
	ashbsb_check( '2027-02-28 21:00' === $ashbsb_local( $ashbsb_sub->next_payment() ), 'first renewal on the last day of February, store time, got ' . $ashbsb_local( $ashbsb_sub->next_payment() ) );

	// Month maths in store time: from 28 Feb 21:00 (1 March in UTC) the next bill is 31 March 21:00, store time.
	$ashbsb_next = Frequency::from( 'month', 1 )->next( $ashbsb_sub->next_payment(), 31 );
	ashbsb_check( '2027-03-31 21:00' === $ashbsb_local( $ashbsb_next ), 'next month lands on the 31st, store time, got ' . $ashbsb_local( $ashbsb_next ) );
	ashbsb_check( 'UTC' === $ashbsb_next->getTimezone()->getName(), 'dates are still stored in UTC' );

	// The admin date picker: the new billing day is the picked day in store time.
	wp_set_current_user( 1 );
	ashbsb_check( array() === OrderBox::apply( Subscription::get_fresh( $ashbsb_sub->id() ), '', '2099-01-31' ), 'admin date change applied' );
	$ashbsb_after = Subscription::get_fresh( $ashbsb_sub->id() );
	ashbsb_check( '2099-01-31 21:00' === $ashbsb_local( $ashbsb_after->next_payment() ), 'admin date kept the store time of day' );
	ashbsb_check( 31 === $ashbsb_after->anchor_day(), 'admin date: billing day is the 31st (store time), got ' . $ashbsb_after->anchor_day() );
	wp_set_current_user( 0 );
} finally {
	update_option( 'timezone_string', $ashbsb_old_tz );
	update_option( 'gmt_offset', $ashbsb_old_off );
}

echo "OK review-e-timezone\n";
