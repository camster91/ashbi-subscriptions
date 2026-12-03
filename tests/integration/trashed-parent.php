<?php
/**
 * Integration: a subscription whose first (parent) order is trashed or cancelled is never billed again,
 * and a charge is never attempted for a renewal that is no longer unpaid or a subscription that has ended.
 * Runs with HPOS on and off (CI matrix).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

// Every check runs and each failure is printed, so one run shows every finding that fails.
$GLOBALS['ashbsb_failed'] = array();
$ashbsb_soft = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		$GLOBALS['ashbsb_failed'][] = $message;
		echo 'FAILED: ' . $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
	}
};

ashbsb_use_test_stripe();
add_filter( 'pre_wp_mail', '__return_true' );

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_now  = new DateTimeImmutable( 'now', $ashbsb_utc );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Trash test' );
$ashbsb_prod->set_regular_price( '12' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_new = static function ( string $method = 'cheque', string $next = '+1 hour' ) use ( $ashbsb_prod, $ashbsb_utc ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'trash@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '12' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_trash' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_trash' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( $next, $ashbsb_utc ), 'T' );
};
$ashbsb_job      = static fn( int $id ) => as_next_scheduled_action( Schedule::RENEW, array( $id ), Schedule::GROUP );
$ashbsb_renewals = static fn( int $id ): array => array_map(
	'intval',
	(array) wc_get_orders(
		array(
			'type'       => 'shop_order',
			'status'     => 'any',
			'limit'      => -1,
			'return'     => 'ids',
			'meta_key'   => Subscription::PARENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test.
			'meta_value' => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- test.
		)
	)
);
$ashbsb_due_at = static fn( int $id ): DateTimeImmutable => Subscription::get_fresh( $id )->next_payment()->modify( '+5 minutes' );

// 1. The shop trashes an active subscription's first order (the normal way): the subscription is cancelled,
// its renewal job removed, and a renewal run at (or after) the due time bills nothing.
$ashbsb_sub = $ashbsb_new();
$ashbsb_id  = $ashbsb_sub->id();
$ashbsb_due = $ashbsb_due_at( $ashbsb_id );
$ashbsb_soft( false !== $ashbsb_job( $ashbsb_id ), 'renewal job queued before the trash' );
wc_get_order( $ashbsb_id )->delete( false ); // Trash, not delete.
$ashbsb_soft( 'trash' === wc_get_order( $ashbsb_id )->get_status(), 'first order is in the trash' );
$ashbsb_soft( 'cancelled' === Subscription::get_fresh( $ashbsb_id )->status(), 'trashing the first order cancels the subscription, got ' . Subscription::get_fresh( $ashbsb_id )->status() );
$ashbsb_soft( false === $ashbsb_job( $ashbsb_id ), 'trashing the first order removes its renewal job' );
$ashbsb_soft( null === Runner::run( $ashbsb_id, $ashbsb_due ), 'a run after the trash renews nothing' );
$ashbsb_soft( array() === $ashbsb_renewals( $ashbsb_id ), 'no renewal order for a trashed first order' );
$ashbsb_soft( false === $ashbsb_job( $ashbsb_id ), 'no renewal job after the run' );

// Restored from the trash: the subscription stays cancelled (cancelled is final) and nothing is queued.
if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
	wc_get_order( $ashbsb_id )->untrash();
} else {
	wp_untrash_post( $ashbsb_id );
}
$ashbsb_soft( 'trash' !== wc_get_order( $ashbsb_id )->get_status(), 'first order restored from the trash' );
$ashbsb_soft( 'cancelled' === Subscription::get_fresh( $ashbsb_id )->status(), 'restored first order: subscription stays cancelled' );
$ashbsb_soft( null === Runner::run( $ashbsb_id, $ashbsb_due ) && array() === $ashbsb_renewals( $ashbsb_id ) && false === $ashbsb_job( $ashbsb_id ), 'restored first order: still nothing billed or queued' );

// 2. The first order ends up in the trash without the trash hooks firing (e.g. trashed while the plugin was
// inactive): the queued job still must not bill, and must not queue the next one.
$ashbsb_quiet    = $ashbsb_new();
$ashbsb_quiet_id = $ashbsb_quiet->id();
$ashbsb_due      = $ashbsb_due_at( $ashbsb_quiet_id );
$ashbsb_o        = wc_get_order( $ashbsb_quiet_id );
$ashbsb_o->set_status( 'trash' );
$ashbsb_o->save();
$ashbsb_soft( 'trash' === wc_get_order( $ashbsb_quiet_id )->get_status(), 'first order quietly in the trash' );
$ashbsb_soft( null === Runner::run( $ashbsb_quiet_id, $ashbsb_due ), 'queued job on a trashed first order renews nothing' );
$ashbsb_soft( array() === $ashbsb_renewals( $ashbsb_quiet_id ), 'no renewal order for a quietly trashed first order' );
$ashbsb_soft( false === $ashbsb_job( $ashbsb_quiet_id ), 'no next renewal job for a trashed first order' );
$ashbsb_soft( 'cancelled' === Subscription::get_fresh( $ashbsb_quiet_id )->status(), 'the run cancels a subscription whose first order is in the trash' );
Schedule::sync( $ashbsb_quiet_id );
$ashbsb_soft( false === $ashbsb_job( $ashbsb_quiet_id ), 'sync queues nothing for a trashed first order' );

// 3. The same for a first order that is cancelled without the status hook (the hook path is tested in start.php).
$ashbsb_c    = $ashbsb_new();
$ashbsb_c_id = $ashbsb_c->id();
$ashbsb_due  = $ashbsb_due_at( $ashbsb_c_id );
remove_action( 'woocommerce_order_status_cancelled', array( \Ashbi\Subscriptions\Checkout\Starter::class, 'on_first_order_ended' ) );
wc_get_order( $ashbsb_c_id )->update_status( 'cancelled' );
add_action( 'woocommerce_order_status_cancelled', array( \Ashbi\Subscriptions\Checkout\Starter::class, 'on_first_order_ended' ) );
$ashbsb_soft( null === Runner::run( $ashbsb_c_id, $ashbsb_due ) && array() === $ashbsb_renewals( $ashbsb_c_id ), 'cancelled first order: nothing renewed' );
$ashbsb_soft( false === $ashbsb_job( $ashbsb_c_id ), 'cancelled first order: nothing queued' );

// 4. Finding 5: a charge is never tried for a renewal that is not unpaid, or for a subscription that ended.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_s   = $ashbsb_new( 'stripe_ashbsbtest', '-1 hour' );
$ashbsb_ren = Runner::run( $ashbsb_s->id() );
$ashbsb_soft( $ashbsb_ren instanceof WC_Order && 1 === count( Ashbsb_Test_Stripe_Gateway::$charged ), 'first charge tried (declined)' );
$ashbsb_ren = wc_get_order( $ashbsb_ren->get_id() );
$ashbsb_ren->update_status( 'cancelled' );
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_out = ( new StripeGateway() )->charge( wc_get_order( $ashbsb_ren->get_id() ) );
$ashbsb_soft( array() === Ashbsb_Test_Stripe_Gateway::$charged, 'cancelled renewal: the gateway is never called' );
$ashbsb_soft( 'paid' !== $ashbsb_out, 'cancelled renewal is not reported as paid' );

$ashbsb_s2   = $ashbsb_new( 'stripe_ashbsbtest', '-1 hour' );
$ashbsb_ren2 = Runner::run( $ashbsb_s2->id() ); // Declined, so the renewal stays failed (unpaid).
Subscription::get_fresh( $ashbsb_s2->id() )->move_to( 'cancelled' );
$ashbsb_ren2 = wc_get_order( $ashbsb_ren2->get_id() );
$ashbsb_ren2->set_status( 'failed' ); // Even if the renewal itself were still unpaid.
$ashbsb_ren2->save();
Ashbsb_Test_Stripe_Gateway::$charged = array();
( new StripeGateway() )->charge( wc_get_order( $ashbsb_ren2->get_id() ) );
$ashbsb_soft( array() === Ashbsb_Test_Stripe_Gateway::$charged, 'cancelled subscription: the gateway is never called' );

// The subscription is cancelled between creating the renewal and paying it (another request): no charge.
Ashbsb_Test_Stripe_Gateway::$outcome = 'paid';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_s3     = $ashbsb_new( 'stripe_ashbsbtest', '-1 hour' );
$ashbsb_cancel = static function ( $payer, $sub ) {
	Subscription::get_fresh( $sub->id() )?->move_to( 'cancelled', 'cancelled mid-renewal' );
	return $payer;
};
add_filter( 'ashbsb_payer', $ashbsb_cancel, 20, 2 );
$ashbsb_ren3 = Runner::run( $ashbsb_s3->id() );
remove_filter( 'ashbsb_payer', $ashbsb_cancel, 20 );
$ashbsb_soft( array() === Ashbsb_Test_Stripe_Gateway::$charged, 'cancelled mid-renewal: the gateway is never called' );
$ashbsb_soft( ! ( $ashbsb_ren3 instanceof WC_Order ) || ! wc_get_order( $ashbsb_ren3->get_id() )->is_paid(), 'cancelled mid-renewal: nothing paid' );

ashbsb_check( array() === $GLOBALS['ashbsb_failed'], count( $GLOBALS['ashbsb_failed'] ) . ' check(s) failed: ' . implode( ' | ', $GLOBALS['ashbsb_failed'] ) );
echo "OK trashed-parent\n";
