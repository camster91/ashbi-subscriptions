<?php
/**
 * Integration: the "Ready to renew" warning banner — who sees it, where, what it counts, and its cache.
 * Other scripts share this database, so counts are checked on chosen subscriptions (tally) or as changes.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Notice;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$GLOBALS['ashbsb_made'] = array();

ashbsb_use_test_bnpl();
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Notice test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_sub_for = static function ( string $method, string $status = 'active' ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_notice' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_notice' );
	$o->calculate_totals();
	$o->save();
	$GLOBALS['ashbsb_made'][] = $o->get_id();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, $status, new DateTimeImmutable( '+10 days', new DateTimeZone( 'UTC' ) ), 'T' );
};

$ashbsb_card   = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_paused = $ashbsb_sub_for( 'stripe_ashbsbtest', 'paused' );
$ashbsb_cheque = $ashbsb_sub_for( 'cheque' );
$ashbsb_bnpl   = $ashbsb_sub_for( 'stripe_ashbsbbnpl' );
$ashbsb_gone   = $ashbsb_sub_for( 'stripe_gone' );
$ashbsb_ended  = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_ended->move_to( 'cancelled' );
$ashbsb_ids = array( $ashbsb_card->id(), $ashbsb_paused->id(), $ashbsb_cheque->id(), $ashbsb_bnpl->id(), $ashbsb_ended->id() );

// A subscription whose Stripe method is gone is counted, with that reason.
$ashbsb_t = Notice::tally( array( $ashbsb_gone->id(), $ashbsb_cheque->id() ), false );
ashbsb_check( 1 === $ashbsb_t['count'] && 'gateway_missing' === $ashbsb_t['reason'], 'missing Stripe method: counted as gateway_missing' );
$ashbsb_gone->move_to( 'cancelled' );

// Live subscriptions only.
$ashbsb_live = Notice::live_ids();
ashbsb_check( in_array( $ashbsb_card->id(), $ashbsb_live, true ) && in_array( $ashbsb_paused->id(), $ashbsb_live, true ) && ! in_array( $ashbsb_ended->id(), $ashbsb_live, true ), 'live = trial, active, paused, past due; not cancelled' );

// Everything fine: nothing counted.
ashbsb_check( 0 === Notice::tally( $ashbsb_ids, false )['count'], 'all fine: nothing affected' );
ashbsb_check( 0 === Notice::tally( array( $ashbsb_cheque->id() ), false )['count'], 'cheque-only store: never counted' );
ashbsb_check( 0 === Notice::tally( array( $ashbsb_bnpl->id() ), false )['count'], 'pay-later only: never counted' );

// Saved cards off: the card and paused card subscriptions are counted; cheque, pay-later and cancelled are not.
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
$ashbsb_t = Notice::tally( $ashbsb_ids, false );
ashbsb_check( 2 === $ashbsb_t['count'] && 'saved_cards' === $ashbsb_t['reason'], 'saved cards off: 2 affected, reason saved_cards (got ' . wp_json_encode( $ashbsb_t ) . ')' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

// Gateway switched off: renewals still charge, so nothing is counted.
$ashbsb_gw          = WC()->payment_gateways()->payment_gateways()['stripe_ashbsbtest'];
$ashbsb_gw->enabled = 'no';
ashbsb_check( 0 === Notice::tally( $ashbsb_ids, false )['count'], 'gateway switched off: not counted' );
$ashbsb_gw->enabled = 'yes';

// Hourly check broken: every live subscription is late, whatever it pays with.
$ashbsb_t = Notice::tally( $ashbsb_ids, true );
ashbsb_check( 4 === $ashbsb_t['count'] && 'hourly_check' === $ashbsb_t['reason'], 'hourly check broken: all 4 live counted' );

// The banner text.
$ashbsb_html = Notice::html( array( 'count' => 1, 'reason' => 'saved_cards' ) );
ashbsb_check( false !== strpos( $ashbsb_html, '1 subscription ' ) && false !== stripos( $ashbsb_html, 'invoice' ) && false !== strpos( $ashbsb_html, 'See what to fix' ) && false !== strpos( $ashbsb_html, 'tab=ashbsb' ), 'banner: one subscription, invoices, link to the checklist' );
$ashbsb_html = Notice::html( array( 'count' => 3, 'reason' => 'hourly_check' ) );
ashbsb_check( false !== strpos( $ashbsb_html, '3 subscriptions' ) && false !== strpos( $ashbsb_html, 'won’t renew on time' ), 'banner: hourly copy, plural' );
ashbsb_check( '' === Notice::html( array( 'count' => 0, 'reason' => '' ) ), 'banner: nothing when nothing is affected' );

// Where and to whom it shows.
$ashbsb_manager = wp_insert_user( array( 'user_login' => 'ntmgr' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'ntmgr' . wp_rand() . '@example.com', 'role' => 'shop_manager' ) );
$ashbsb_editor  = wp_insert_user( array( 'user_login' => 'nted' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'nted' . wp_rand() . '@example.com', 'role' => 'editor' ) );
$ashbsb_screen  = static function ( string $id ) {
	return WP_Screen::get( $id );
};
if ( ! class_exists( 'WP_Screen' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
}
wp_set_current_user( $ashbsb_manager );
ashbsb_check( Notice::should_show( $ashbsb_screen( 'woocommerce_page_wc-orders' ) ), 'shop manager on Orders: shown' );
ashbsb_check( Notice::should_show( $ashbsb_screen( 'dashboard' ) ), 'shop manager on the Dashboard: shown' );
ashbsb_check( ! Notice::should_show( $ashbsb_screen( 'edit-post' ) ), 'Posts screen: not shown' );
$_GET['tab'] = 'ashbsb';
ashbsb_check( ! Notice::should_show( $ashbsb_screen( 'woocommerce_page_wc-settings' ) ), 'the Subscriptions settings tab itself: not shown' );
$_GET['tab'] = 'checkout';
ashbsb_check( Notice::should_show( $ashbsb_screen( 'woocommerce_page_wc-settings' ) ), 'other settings tabs: shown' );
unset( $_GET['tab'] );
wp_set_current_user( $ashbsb_editor );
ashbsb_check( ! Notice::should_show( $ashbsb_screen( 'woocommerce_page_wc-orders' ) ), 'user without manage_woocommerce: not shown' );
wp_set_current_user( 0 );

// The cache. Subscription changes (every renewal, checkout and status move) don't make an admin page recount:
// they mark the count stale and queue one background recount. Settings and plugin changes recount at once.
$ashbsb_fresh = static function ( int $count, string $reason = 'saved_cards', int $age = 0 ): void {
	update_option( Notice::OPTION, array( 'count' => $count, 'reason' => $reason, 'methods' => array(), 'at' => time() - $age, 'stale' => false ), false );
};
$ashbsb_fresh( 999 );
ashbsb_check( 999 === Notice::affected()['count'], 'fresh count reused' );
as_unschedule_all_actions( Notice::RECOUNT, array(), Schedule::GROUP );
do_action( Subscription::CHANGED, $ashbsb_card->id() );
ashbsb_check( 999 === Notice::affected()['count'], 'after a subscription change the last count still shows (no recount on the page)' );
ashbsb_check( as_has_scheduled_action( Notice::RECOUNT, array(), Schedule::GROUP ), 'and one background recount is queued' );
do_action( Notice::RECOUNT );
ashbsb_check( 999 !== Notice::affected()['count'], 'the background recount updates it' );
$ashbsb_fresh( 999, 'saved_cards', 11 * MINUTE_IN_SECONDS );
ashbsb_check( 999 !== Notice::affected()['count'], 'a count older than 10 minutes is recounted' );
$ashbsb_fresh( 999, 'hourly_check', 2 * MINUTE_IN_SECONDS );
ashbsb_check( 999 !== Notice::affected()['count'], 'an hourly-check warning is only trusted for a minute' );
foreach ( array(
	'saving WooCommerce settings'        => static fn() => do_action( 'woocommerce_update_options' ),
	'saving the Stripe plugin settings'  => static fn() => update_option( 'woocommerce_stripe_settings', array( 'saved_cards' => 'yes', 'ashbsb_test' => wp_rand() ) ),
	'switching a plugin off'             => static fn() => do_action( 'deactivated_plugin', 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php', false ),
) as $ashbsb_what => $ashbsb_do ) {
	$ashbsb_fresh( 999 );
	$ashbsb_do();
	ashbsb_check( false === get_option( Notice::OPTION ), $ashbsb_what . ' clears the count, so the banner is right on the next page' );
}

// Updating a plugin clears it too. (Firing the real hook needs a real upgrader object; WooCommerce listens to it as well.)
ashbsb_check( false !== has_action( 'upgrader_process_complete', array( Notice::class, 'flush' ) ), 'updating a plugin clears the count' );

// Leave nothing live behind: later scripts sweep every due subscription.
foreach ( $GLOBALS['ashbsb_made'] as $ashbsb_made_id ) {
	$ashbsb_made_sub = Subscription::get_fresh( (int) $ashbsb_made_id );
	if ( null !== $ashbsb_made_sub && ! \Ashbi\Subscriptions\Domain\Status::is_ended( $ashbsb_made_sub->status() ) ) {
		$ashbsb_made_sub->move_to( 'cancelled' );
	}
}

echo "Ready to renew: banner passed.\n";
