<?php
/**
 * Integration: "Subscriptions" view and status column on the Orders screen (HPOS and posts).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\OrdersList;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

// A clean slate so counts are exact on a reused local site.
foreach ( wc_get_orders( array( 'limit' => -1, 'type' => 'shop_order', 'status' => 'any' ) ) as $ashbsb_old ) {
	$ashbsb_old->delete( true );
}
$ashbsb_utc = new DateTimeZone( 'UTC' );
$ashbsb_a   = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'week', 2 ), 3, 'active', new DateTimeImmutable( '2027-02-14 15:00:00', $ashbsb_utc ), 't' );
$ashbsb_b   = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'month', 1 ), 3, 'trial', new DateTimeImmutable( '2027-02-20 15:00:00', $ashbsb_utc ), 't' );
$ashbsb_ren = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_ren->update_meta_data( Subscription::PARENT, (string) $ashbsb_a->id() );
$ashbsb_ren->save();
$ashbsb_plain = wc_create_order( array( 'customer_id' => 1 ) );

// Filter off: args unchanged.
$_GET = array();
$ashbsb_args = array( 'limit' => 20, 'type' => 'shop_order', 'status' => 'any' );
ashbsb_check( $ashbsb_args === OrdersList::filter_args( $ashbsb_args ), 'no filter, no change' );

// Filter on: exactly the two parents.
$_GET = array( 'ashbsb' => 'subscriptions' );
ashbsb_check( OrdersList::is_filtering(), 'filtering' );
$ashbsb_ids = wc_get_orders( OrdersList::filter_args( $ashbsb_args + array( 'return' => 'ids' ) ) );
sort( $ashbsb_ids );
$ashbsb_want = array( $ashbsb_a->id(), $ashbsb_b->id() );
sort( $ashbsb_want );
ashbsb_check( $ashbsb_want === array_map( 'intval', $ashbsb_ids ), 'only subscriptions listed, got ' . implode( ',', $ashbsb_ids ) );
$ashbsb_vars = OrdersList::filter_request( array( 'post_type' => 'shop_order' ) );
ashbsb_check( Subscription::STATUS === ( $ashbsb_vars['meta_key'] ?? '' ) && 'EXISTS' === ( $ashbsb_vars['meta_compare'] ?? '' ), 'posts screen filter' );
ashbsb_check( array( 'post_type' => 'page' ) === OrdersList::filter_request( array( 'post_type' => 'page' ) ), 'other post lists untouched' );
$_GET = array( 'ashbsb' => '<script>' );
ashbsb_check( ! OrdersList::is_filtering(), 'unknown filter value ignored' );

// The view link.
$_GET = array( 'ashbsb' => 'subscriptions' );
$ashbsb_views = OrdersList::views( array( 'all' => '<a href="#">All</a>' ) );
ashbsb_check( isset( $ashbsb_views['ashbsb_subscriptions'] ) && false !== strpos( $ashbsb_views['ashbsb_subscriptions'], 'Subscriptions <span class="count">(2)</span>' ), 'view link with count: ' . ( $ashbsb_views['ashbsb_subscriptions'] ?? '' ) );
ashbsb_check( false !== strpos( $ashbsb_views['ashbsb_subscriptions'], 'current' ), 'marked current while filtering' );
$_GET = array();

// The column.
update_option( 'timezone_string', 'America/Toronto' );
$ashbsb_col = OrdersList::column_html( wc_get_order( $ashbsb_a->id() ) );
ashbsb_check( false !== strpos( $ashbsb_col, 'Active' ) && false !== strpos( $ashbsb_col, 'February 14, 2027' ), 'badge and next date (store time zone): ' . $ashbsb_col );
ashbsb_check( false !== strpos( OrdersList::column_html( wc_get_order( $ashbsb_b->id() ) ), 'Free trial' ), 'trial badge' );
$ashbsb_rcol = OrdersList::column_html( wc_get_order( $ashbsb_ren->get_id() ) );
ashbsb_check( false !== strpos( $ashbsb_rcol, 'Renewal of #' . $ashbsb_a->id() ) && false !== strpos( $ashbsb_rcol, 'href=' ), 'renewal links its parent: ' . $ashbsb_rcol );
ashbsb_check( '' === OrdersList::column_html( wc_get_order( $ashbsb_plain->get_id() ) ), 'plain order: empty' );
foreach ( array( 'active' => 'Active', 'trial' => 'Free trial', 'paused' => 'Paused', 'past_due' => 'Payment failed', 'pending_cancel' => 'Cancels at period end', 'cancelled' => 'Cancelled', 'expired' => 'Ended' ) as $ashbsb_s => $ashbsb_l ) {
	ashbsb_check( $ashbsb_l === OrdersList::label( $ashbsb_s ), "label $ashbsb_s" );
}
update_option( 'timezone_string', '' );

// Columns are added after the order status column.
$ashbsb_cols = OrdersList::columns( array( 'cb' => '', 'order_number' => 'Order', 'order_status' => 'Status', 'order_total' => 'Total' ) );
ashbsb_check( array( 'cb', 'order_number', 'order_status', 'ashbsb_subscription', 'order_total' ) === array_keys( $ashbsb_cols ), 'column placed after status' );

echo "OK orders-list\n";
