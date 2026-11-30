<?php
/**
 * Integration: the subscription box on the order — what it shows and how admin actions change the subscription.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\OrderBox;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc = new DateTimeZone( 'UTC' );
$ashbsb_new = static function ( string $status = 'active', string $next = '2099-01-31 15:00:00' ) use ( $ashbsb_utc ): Subscription {
	return Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'month', 1 ), 31, $status, new DateTimeImmutable( $next, $ashbsb_utc ), '$20.00 every month until you cancel <i>x</i>' );
};
$ashbsb_admin = wp_insert_user( array( 'user_login' => 'boxadmin' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'boxadmin' . wp_rand() . '@example.com', 'role' => 'shop_manager', 'display_name' => 'Pat Manager' ) );
$ashbsb_cust  = wp_insert_user( array( 'user_login' => 'boxcust' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'boxcust' . wp_rand() . '@example.com', 'role' => 'customer' ) );
wp_set_current_user( $ashbsb_admin );

// What the box shows.
$ashbsb_sub  = $ashbsb_new();
$ashbsb_html = OrderBox::html( wc_get_order( $ashbsb_sub->id() ) );
foreach ( array( 'value="pause"', 'value="cancel_end"', 'value="cancel_now"', 'name="ashbsb_next_date"', 'every month', 'Active', '&lt;i&gt;x&lt;/i&gt;' ) as $ashbsb_needle ) {
	ashbsb_check( false !== strpos( $ashbsb_html, $ashbsb_needle ), 'box shows ' . $ashbsb_needle );
}
ashbsb_check( false === strpos( $ashbsb_html, 'value="resume"' ) && false === strpos( $ashbsb_html, '<i>x</i>' ), 'no resume for an active subscription; terms escaped' );
$ashbsb_done = $ashbsb_new();
$ashbsb_done->move_to( 'cancelled' );
$ashbsb_dhtml = OrderBox::html( wc_get_order( $ashbsb_done->id() ) );
ashbsb_check( false === strpos( $ashbsb_dhtml, 'name="ashbsb_action"' ) && false === strpos( $ashbsb_dhtml, 'name="ashbsb_next_date"' ), 'cancelled: no controls' );
$ashbsb_ren = wc_create_order();
$ashbsb_ren->update_meta_data( Subscription::PARENT, (string) $ashbsb_sub->id() );
$ashbsb_ren->save();
ashbsb_check( false !== strpos( OrderBox::html( wc_get_order( $ashbsb_ren->get_id() ) ), 'Renewal of #' . $ashbsb_sub->id() ), 'renewal box links its parent' );
ashbsb_check( '' === OrderBox::html( wc_create_order() ), 'plain order: no box content' );

// Actions.
OrderBox::apply( $ashbsb_sub, 'pause', '' );
ashbsb_check( 'paused' === Subscription::get( $ashbsb_sub->id() )->status(), 'pause' );
$ashbsb_sub->set_next_payment( new DateTimeImmutable( '2020-01-31 15:00:00', $ashbsb_utc ) );
OrderBox::apply( Subscription::get( $ashbsb_sub->id() ), 'resume', '' );
$ashbsb_r = Subscription::get( $ashbsb_sub->id() );
ashbsb_check( 'active' === $ashbsb_r->status() && $ashbsb_r->next_payment() > new DateTimeImmutable( 'now', $ashbsb_utc ), 'resume moves a past next payment into the future' );
$ashbsb_notes = implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $ashbsb_sub->id() ) ), 'content' ) );
ashbsb_check( false !== strpos( $ashbsb_notes, 'Pat Manager' ), 'notes name the user' );
OrderBox::apply( Subscription::get( $ashbsb_sub->id() ), 'bogus', '' );
ashbsb_check( 'active' === Subscription::get( $ashbsb_sub->id() )->status(), 'unknown action ignored' );
OrderBox::apply( Subscription::get( $ashbsb_sub->id() ), 'cancel_end', '' );
ashbsb_check( 'pending_cancel' === Subscription::get( $ashbsb_sub->id() )->status(), 'cancel at period end' );
$ashbsb_msgs = OrderBox::apply( Subscription::get( $ashbsb_done->id() ), 'resume', '' );
ashbsb_check( 'cancelled' === Subscription::get( $ashbsb_done->id() )->status() && array() !== $ashbsb_msgs, 'cancelled cannot be resumed, with a message' );

// Review Focus 4: date typed in the store's time zone.
update_option( 'timezone_string', 'America/Toronto' );
$ashbsb_d = $ashbsb_new( 'active', '2099-01-31 15:00:00' ); // 10:00 in Toronto.
OrderBox::apply( $ashbsb_d, '', '2099-02-15' );
ashbsb_check( '2099-02-15 15:00:00' === Subscription::get( $ashbsb_d->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'Feb 15 Toronto at 10:00 stored as 15:00 UTC, got ' . Subscription::get( $ashbsb_d->id() )->next_payment()->format( 'Y-m-d H:i:s' ) );
$ashbsb_yesterday = ( new DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
$ashbsb_msgs      = OrderBox::apply( Subscription::get( $ashbsb_d->id() ), '', $ashbsb_yesterday );
ashbsb_check( '2099-02-15 15:00:00' === Subscription::get( $ashbsb_d->id() )->next_payment()->format( 'Y-m-d H:i:s' ) && array() !== $ashbsb_msgs, 'past date refused' );
OrderBox::apply( Subscription::get( $ashbsb_d->id() ), '', '2099-13-45' );
ashbsb_check( '2099-02-15 15:00:00' === Subscription::get( $ashbsb_d->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'invalid date refused' );
// Moving a monthly date moves its day of month too.
$ashbsb_mo = $ashbsb_new( 'active', '2099-01-31 15:00:00' );
OrderBox::apply( $ashbsb_mo, '', '2099-02-15' );
$ashbsb_mo = Subscription::get( $ashbsb_mo->id() );
ashbsb_check( 15 === $ashbsb_mo->anchor_day(), 'anchor follows the new date, got ' . $ashbsb_mo->anchor_day() );
ashbsb_check( '2099-03-15' === $ashbsb_mo->frequency()->next( $ashbsb_mo->next_payment(), $ashbsb_mo->anchor_day() )->format( 'Y-m-d' ), 'then bills on the 15th' );
update_option( 'timezone_string', '' );

// A stale box (date shown before something else moved the next payment) doesn't move it back.
$ashbsb_st = $ashbsb_new( 'active', '2099-01-31 15:00:00' );
$ashbsb_st->set_next_payment( new DateTimeImmutable( '2099-03-31 15:00:00', $ashbsb_utc ) ); // e.g. a renewal ran meanwhile.
$_POST = array( 'ashbsb_next_date' => '2099-01-31', 'ashbsb_next_date_shown' => '2099-01-31', 'ashbsb_box_nonce' => wp_create_nonce( 'ashbsb_box_' . $ashbsb_st->id() ) );
OrderBox::save( $ashbsb_st->id() );
ashbsb_check( '2099-03-31 15:00:00' === Subscription::get( $ashbsb_st->id() )->next_payment()->format( 'Y-m-d H:i:s' ), 'unchanged date field leaves the newer next payment alone' );
$_POST = array( 'ashbsb_next_date' => '2099-04-10', 'ashbsb_next_date_shown' => '2099-01-31', 'ashbsb_box_nonce' => wp_create_nonce( 'ashbsb_box_' . $ashbsb_st->id() ) );
OrderBox::save( $ashbsb_st->id() );
ashbsb_check( '2099-04-10' === Subscription::get( $ashbsb_st->id() )->next_payment()->format( 'Y-m-d' ), 'an edited date is applied' );
$_POST = array();
ashbsb_check( false !== strpos( OrderBox::html( wc_get_order( $ashbsb_st->id() ) ), 'name="ashbsb_next_date_shown"' ), 'box carries the shown date' );

// A free trial offers no "Resume".
ashbsb_check( false === strpos( OrderBox::html( wc_get_order( $ashbsb_new( 'trial' )->id() ) ), 'value="resume"' ), 'trial: no resume' );

// Review Focus 5: save() needs the box nonce and the capability.
$ashbsb_s = $ashbsb_new();
$_POST    = array( 'ashbsb_action' => 'pause' );
OrderBox::save( $ashbsb_s->id() );
ashbsb_check( 'active' === Subscription::get( $ashbsb_s->id() )->status(), 'no nonce, no change' );
wp_set_current_user( $ashbsb_cust );
$_POST = array( 'ashbsb_action' => 'pause', 'ashbsb_box_nonce' => wp_create_nonce( 'ashbsb_box_' . $ashbsb_s->id() ) );
OrderBox::save( $ashbsb_s->id() );
ashbsb_check( 'active' === Subscription::get( $ashbsb_s->id() )->status(), 'customer cannot change it' );
wp_set_current_user( $ashbsb_admin );
$_POST = array( 'ashbsb_action' => 'pause', 'ashbsb_box_nonce' => wp_create_nonce( 'ashbsb_box_' . ( $ashbsb_s->id() + 1 ) ) );
OrderBox::save( $ashbsb_s->id() );
ashbsb_check( 'active' === Subscription::get( $ashbsb_s->id() )->status(), 'nonce for another order refused' );
$_POST = array( 'ashbsb_action' => 'pause', 'ashbsb_box_nonce' => wp_create_nonce( 'ashbsb_box_' . $ashbsb_s->id() ) );
OrderBox::save( $ashbsb_s->id() );
ashbsb_check( 'paused' === Subscription::get( $ashbsb_s->id() )->status(), 'shop manager with nonce: applied' );
$_POST = array();
wp_set_current_user( 0 );

echo "OK order-box\n";
