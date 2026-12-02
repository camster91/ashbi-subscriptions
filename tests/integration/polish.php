<?php
/**
 * Integration: v1 polish — fixes for small issues found in the plan reviews.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Actions;
use Ashbi\Subscriptions\Account\Endpoint;
use Ashbi\Subscriptions\Account\Handler;
use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Looks;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Renewal\Retries;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_use_test_stripe();
delete_option( Settings::RETRY_DAYS ); // Default retries (1, 3, 5).
add_filter( 'pre_wp_mail', '__return_true' );
$owner = (int) ( get_user_by( 'login', 'ashbsb_owner' ) ? get_user_by( 'login', 'ashbsb_owner' )->ID : wp_create_user( 'ashbsb_owner', wp_generate_password(), 'owner@example.com' ) );
foreach ( WC_Payment_Tokens::get_customer_tokens( $owner ) as $ashbsb_old ) {
	WC_Payment_Tokens::delete( $ashbsb_old->get_id() );
}
$prod = new WC_Product_Simple();
$prod->set_name( 'Polish test' );
$prod->set_regular_price( '10' );
$prod->set_virtual( true );
$prod->save();
$new = static function ( string $method = 'stripe_ashbsbtest', string $next = '-1 hour', string $status = 'active' ) use ( $prod, $owner ): Subscription {
	$o = wc_create_order( array( 'customer_id' => $owner ) );
	$o->set_billing_email( 'owner@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_p' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_current' );
	$o->calculate_totals();
	$o->save();
	$when = new DateTimeImmutable( $next, new DateTimeZone( 'UTC' ) );
	return Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $when->format( 'j' ), $status, $when, 'T' );
};
$jobs = static fn( int $id ): int => count( as_get_scheduled_actions( array( 'hook' => Retries::HOOK, 'args' => array( $id ), 'group' => 'ashbsb', 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) );
$render = static function ( int $id ): string {
	ob_start();
	Endpoint::render( (string) $id );
	return (string) ob_get_clean();
};

// 1. An accent typed without "#" is kept.
ashbsb_check( '#ff6600' === Looks::clean_accent( 'ff6600' ) && '#aabbcc' === Looks::clean_accent( 'ABC' ), 'accent without #' );

// 2. Stripe 9.x is too old (the order helper we use arrived in 10.0).
ashbsb_check( ! StripeGateway::supports_version( '9.6.0' ) && StripeGateway::supports_version( '10.0.0' ), 'minimum Stripe 10.0' );

// 3. An overdue retry (after a cron stall) is spaced at least a day from now, not run back to back.
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
$s3 = $new();
$r3 = Runner::run( $s3->id() );
$o3 = wc_get_order( $r3->get_id() );
$o3->update_meta_data( Retries::FIRST_FAILURE, (string) ( time() - 30 * DAY_IN_SECONDS ) );
$o3->save();
Retries::after_failure( wc_get_order( $r3->get_id() ), Subscription::get_fresh( $s3->id() ) );
$at = as_next_scheduled_action( Retries::HOOK, array( $r3->get_id() ), 'ashbsb' );
ashbsb_check( is_int( $at ) && $at >= time() + DAY_IN_SECONDS - 60, 'overdue retry spaced a day out: at=' . var_export( $at, true ) . ' now=' . time() . ' status=' . Subscription::get_fresh( $s3->id() )->status() );

// 4. A retry whose payer is no longer automatic (gateway changed) moves to past due, so the customer gets the pay link.
$s4 = $new();
$r4 = Runner::run( $s4->id() );
$p4 = wc_get_order( $s4->id() );
$p4->set_payment_method( 'cod' );
$p4->save();
Retries::run( $r4->get_id() );
ashbsb_check( 'past_due' === Subscription::get_fresh( $s4->id() )->status(), 'manual payer mid-retry: past due, got ' . Subscription::get_fresh( $s4->id() )->status() );

// 5. A busy retry doesn't pile up extra jobs.
$s5 = $new();
$r5 = Runner::run( $s5->id() );
Mutex::acquire( 'pay-' . $r5->get_id(), 30, 0 );
Retries::run( $r5->get_id() );
Retries::run( $r5->get_id() );
Mutex::release( 'pay-' . $r5->get_id() );
ashbsb_check( 1 === $jobs( $r5->get_id() ), 'one queued retry, got ' . $jobs( $r5->get_id() ) );

// 6. WooCommerce's own "order failed" customer email isn't sent for renewals (ours covers it after the last retry).
ashbsb_check( false === apply_filters( 'woocommerce_email_enabled_customer_failed_order', true, wc_get_order( $r5->get_id() ), null ), 'no WC failed email for renewals' );
$plain = wc_create_order();
ashbsb_check( true === apply_filters( 'woocommerce_email_enabled_customer_failed_order', true, $plain, null ), 'WC failed email kept for normal orders' );

// 7. A cancel refused as busy doesn't keep the reason.
$s7 = $new( 'cod', '+10 days' );
Mutex::acquire( 'sub-' . $s7->id(), 30, 0 );
ashbsb_check( '' !== Actions::apply( Subscription::get_fresh( $s7->id() ), $owner, 'cancel', array( 'reason' => 'busy reason' ) ), 'busy cancel refused' );
Mutex::release( 'sub-' . $s7->id() );
ashbsb_check( '' === (string) Subscription::get_fresh( $s7->id() )->order()->get_meta( Actions::REASON ), 'reason not kept after a refused cancel' );

// 8. The cancel message only promises an email when the Cancelled email is on.
$ashbsb_cancel_email          = WC()->mailer()->get_emails()['Ashbsb_Cancelled'];
$ashbsb_cancel_email->enabled = 'no';
wp_set_current_user( $owner );
$s8  = $new( 'cod', '+10 days' );
$res = Handler::handle( array( 'ashbsb_sub' => (string) $s8->id(), 'ashbsb_action' => 'cancel', 'ashbsb_step' => 'final', 'ashbsb_nonce' => wp_create_nonce( 'ashbsb_account_' . $s8->id() ) ), $owner );
$ashbsb_cancel_email->enabled = 'yes';
ashbsb_check( $res['ok'] && false === stripos( $res['message'], 'email' ), 'no email promise when it is off: ' . $res['message'] );

// 9. A cancelled paused subscription says "Ends", not "Active until"; an active one still says "Active until".
$s9 = $new( 'cod', '+10 days' );
Actions::apply( Subscription::get_fresh( $s9->id() ), $owner, 'pause', array( 'periods' => 1 ) );
Actions::apply( Subscription::get_fresh( $s9->id() ), $owner, 'cancel', array() );
$page9 = $render( $s9->id() );
ashbsb_check( false === strpos( $page9, 'Active until' ) && false !== strpos( $page9, '>Ends<' ), 'paused then cancelled: "Ends"' );
Actions::apply( Subscription::get_fresh( $s8->id() ), $owner, 'keep', array() );
Actions::apply( Subscription::get_fresh( $s8->id() ), $owner, 'cancel', array() );
ashbsb_check( false !== strpos( $render( $s8->id() ), 'Active until' ), 'active then cancelled: "Active until"' );

// 10. The card picker preselects the card renewals use now. (The Stripe plugin's own token sync deletes saved cards it
// can't find at Stripe; these test cards only exist locally, so it's switched off here.)
remove_all_filters( 'woocommerce_get_customer_payment_tokens' );
$tok = static function ( string $value ) use ( $owner ): int {
	$t = new WC_Payment_Token_CC();
	$t->set_token( $value );
	$t->set_gateway_id( 'stripe' );
	$t->set_card_type( 'visa' );
	$t->set_last4( 'pm_current' === $value ? '1111' : '2222' );
	$t->set_expiry_month( '12' );
	$t->set_expiry_year( '2030' );
	$t->set_user_id( $owner );
	$t->save();
	return $t->get_id();
};
$other   = $tok( 'pm_other' );
$current = $tok( 'pm_current' );
$s10     = $new( 'stripe_ashbsbtest', '+10 days' );
$page10  = $render( $s10->id() );
ashbsb_check( 1 === preg_match( '/<option value="' . $current . '" selected/', $page10 ) && 1 !== preg_match( '/<option value="' . $other . '" selected/', $page10 ), 'current card preselected' );

echo "OK polish\n";
