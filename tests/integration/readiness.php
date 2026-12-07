<?php
/**
 * Integration: "Ready to renew" — why each subscription renews by card or invoice, the checklist on the
 * Subscriptions settings tab, and the Payment row in the Subscription box.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\OrderBox;
use Ashbi\Subscriptions\Admin\Readiness;
use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\ManualPayer;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$GLOBALS['ashbsb_made'] = array();

ashbsb_use_test_bnpl(); // Registers the reusable stand-in card gateway and the one-off stand-in.
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Ready test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_sub_for = static function ( string $method, string $status = 'active', string $title = '' ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'ready@example.com' );
	$o->set_payment_method( $method );
	if ( '' !== $title ) {
		$o->set_payment_method_title( $title );
	}
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_ready' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_ready' );
	$o->calculate_totals();
	$o->save();
	$GLOBALS['ashbsb_made'][] = $o->get_id();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, $status, new DateTimeImmutable( '+10 days', new DateTimeZone( 'UTC' ) ), 'T' );
};

// Reason codes.
$ashbsb_card   = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_bnpl   = $ashbsb_sub_for( 'stripe_ashbsbbnpl' );
$ashbsb_cheque = $ashbsb_sub_for( 'cheque', 'active', 'Cheque <b>X</b>' );
$ashbsb_gone   = $ashbsb_sub_for( 'stripe_gone' );
ashbsb_check( '' === StripeGateway::renewal_reason( $ashbsb_card ), 'card subscription: charged automatically' );
ashbsb_check( 'one_off' === StripeGateway::renewal_reason( $ashbsb_bnpl ), 'pay-later subscription: one_off' );
ashbsb_check( 'not_stripe' === StripeGateway::renewal_reason( $ashbsb_cheque ), 'cheque subscription: not_stripe' );
ashbsb_check( 'gateway_missing' === StripeGateway::renewal_reason( $ashbsb_gone ), 'gateway no longer registered: gateway_missing' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
ashbsb_check( 'saved_cards' === StripeGateway::renewal_reason( $ashbsb_card ), 'saved cards off: saved_cards' );

// The reason never disagrees with the real payer decision.
foreach ( array( false, true ) as $ashbsb_saved ) {
	Ashbsb_Test_Stripe_Gateway::$saved_cards = $ashbsb_saved;
	foreach ( array( $ashbsb_card, $ashbsb_bnpl, $ashbsb_cheque, $ashbsb_gone ) as $ashbsb_s ) {
		ashbsb_check( ( '' === StripeGateway::renewal_reason( $ashbsb_s ) ) === ( Runner::payer( $ashbsb_s ) instanceof AutoPayer ), 'reason agrees with the payer for ' . $ashbsb_s->order()->get_payment_method() . ( $ashbsb_saved ? ' (saved cards on)' : ' (saved cards off)' ) );
	}
}
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

// Turning the gateway off stops new sign-ups, not renewals.
$ashbsb_gw          = WC()->payment_gateways()->payment_gateways()['stripe_ashbsbtest'];
$ashbsb_gw->enabled = 'no';
ashbsb_check( '' === StripeGateway::renewal_reason( $ashbsb_card ) && Runner::payer( $ashbsb_card ) instanceof AutoPayer, 'gateway switched off: existing subscription still charged' );
$ashbsb_gw->enabled = 'yes';

// The checklist.
$ashbsb_ids = array_column( Readiness::checks(), 'id' );
ashbsb_check( array( 'stripe_plugin', 'stripe_enabled', 'saved_cards', 'payment_methods', 'hourly_check', 'products', 'stripe_mode' ) === $ashbsb_ids, 'checklist lines in order: ' . implode( ',', $ashbsb_ids ) );
foreach ( Readiness::checks() as $ashbsb_c ) {
	ashbsb_check( in_array( $ashbsb_c['state'], array( 'ok', 'problem', 'info' ), true ) && '' !== trim( $ashbsb_c['label'] ), 'line ' . $ashbsb_c['id'] . ' has a state and a label' );
	ashbsb_check( 'problem' !== $ashbsb_c['state'] || '' !== $ashbsb_c['fix_url'], 'problem line ' . $ashbsb_c['id'] . ' has a Fix it link' );
}
$ashbsb_state = static function ( string $id ): string {
	foreach ( Readiness::checks() as $c ) {
		if ( $id === $c['id'] ) {
			return $c['state'];
		}
	}
	return '';
};
ashbsb_check( 'ok' === $ashbsb_state( 'stripe_plugin' ), 'Stripe plugin present and supported' );
ashbsb_check( 'ok' === $ashbsb_state( 'stripe_enabled' ), 'a Stripe gateway can renew' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
ashbsb_check( 'problem' === $ashbsb_state( 'saved_cards' ), 'saved cards off on the stand-in gateway: problem' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;

// A live subscription whose Stripe method is no longer registered: the checklist names it (the banner links here).
$ashbsb_line = static function ( string $id ): array {
	foreach ( Readiness::checks() as $c ) {
		if ( $id === $c['id'] ) {
			return $c;
		}
	}
	return array();
};
$ashbsb_pm = $ashbsb_line( 'payment_methods' );
ashbsb_check( 'problem' === $ashbsb_pm['state'] && false !== strpos( $ashbsb_pm['label'], 'stripe_gone' ) && '' !== $ashbsb_pm['fix_url'], 'missing Stripe method: problem line naming it, with a Fix it link' );
$ashbsb_gone->move_to( 'cancelled' );
ashbsb_check( false === strpos( (string) $ashbsb_line( 'payment_methods' )['label'], 'stripe_gone' ), 'once that subscription has ended, the method is no longer listed' );

// A product offering Subscribe and save makes the products line ready.
$ashbsb_prod->update_meta_data( '_ashbsb_enabled', 'yes' );
$ashbsb_prod->update_meta_data( '_ashbsb_frequencies', '1_month' );
$ashbsb_prod->save();
ashbsb_check( 'ok' === $ashbsb_state( 'products' ), 'a subscription product exists' );

// The hourly check, judged at a fixed moment long ago so jobs other scripts left overdue can't hide a wrong answer.
$ashbsb_then   = time() - 10 * YEAR_IN_SECONDS;
$ashbsb_hourly = static function () use ( $ashbsb_then ): string {
	return Readiness::evaluate( Readiness::sweep_facts( $ashbsb_then ) )['hourly_check'];
};
Schedule::ensure_sweep();
ashbsb_check( 'ok' === $ashbsb_hourly(), 'hourly check scheduled, nothing late: ok' );
as_unschedule_all_actions( Schedule::SWEEP, array(), Schedule::GROUP );
ashbsb_check( 'problem' === $ashbsb_hourly(), 'hourly check missing: problem' );
Schedule::ensure_sweep();
ashbsb_check( 'ok' === $ashbsb_hourly(), 'scheduled again: ok' );
as_schedule_single_action( $ashbsb_then - 3 * HOUR_IN_SECONDS, 'ashbsb_ready_test_late', array(), Schedule::GROUP );
ashbsb_check( 'ok' === $ashbsb_hourly(), 'a job a few hours late (a quiet night): still ok' );
as_schedule_single_action( $ashbsb_then - 2 * DAY_IN_SECONDS, 'ashbsb_ready_test_late', array(), Schedule::GROUP );
ashbsb_check( 'problem' === $ashbsb_hourly(), 'a job two days late: problem' );
as_unschedule_all_actions( 'ashbsb_ready_test_late', array(), Schedule::GROUP );
ashbsb_check( 'ok' === $ashbsb_hourly(), 'late jobs gone: ok' );

// The checklist on the Subscriptions settings tab.
ob_start();
Settings::output();
$ashbsb_page = (string) ob_get_clean();
ashbsb_check( false !== strpos( $ashbsb_page, 'Ready to renew' ) && false !== strpos( $ashbsb_page, 'data-check="hourly_check"' ) && false !== strpos( $ashbsb_page, 'ashbsb_reminder_days' ), 'settings tab shows the checklist above the settings' );
ashbsb_check( strpos( $ashbsb_page, 'Ready to renew' ) < strpos( $ashbsb_page, 'ashbsb_reminder_days' ), 'checklist comes first' );
as_unschedule_all_actions( Schedule::SWEEP, array(), Schedule::GROUP );
$ashbsb_html = Readiness::render();
ashbsb_check( 1 === preg_match( '/<li[^>]*data-check="hourly_check"[^>]*data-state="problem"[^>]*>.*?Needs attention.*?Fix it/s', $ashbsb_html ), 'a problem line says "Needs attention" in words and has a Fix it link' );
ashbsb_check( 1 === preg_match( '/<li[^>]*data-check="products"[^>]*data-state="ok"[^>]*>.*?Ready/s', $ashbsb_html ), 'an ok line says "Ready" in words' );
Schedule::ensure_sweep();

// The Payment row in the Subscription box.
$ashbsb_box = static function ( Subscription $s ): string {
	return OrderBox::html( wc_get_order( $s->id() ) );
};
ashbsb_check( false !== strpos( $ashbsb_box( $ashbsb_card ), 'Card, charged automatically' ), 'box: card subscription' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = false;
$ashbsb_b = $ashbsb_box( $ashbsb_card );
ashbsb_check( false !== strpos( $ashbsb_b, 'Invoice email' ) && false !== stripos( $ashbsb_b, 'saved cards' ) && false !== strpos( $ashbsb_b, esc_url( Readiness::settings_url() ) ), 'box: saved cards off explains why and links to the checklist' );
Ashbsb_Test_Stripe_Gateway::$saved_cards = true;
$ashbsb_b = $ashbsb_box( $ashbsb_bnpl );
ashbsb_check( false !== strpos( $ashbsb_b, 'Invoice email' ) && false !== strpos( $ashbsb_b, 'can’t be charged again' ) && false === strpos( $ashbsb_b, esc_url( Readiness::settings_url() ) ), 'box: pay-later explains why, no checklist link' );
$ashbsb_b = $ashbsb_box( $ashbsb_cheque );
ashbsb_check( false !== strpos( $ashbsb_b, 'Paid with Cheque &lt;b&gt;X&lt;/b&gt;' ) && false === strpos( $ashbsb_b, '<b>X</b>' ), 'box: cheque names the method, escaped' );
$ashbsb_paused = $ashbsb_sub_for( 'stripe_ashbsbtest', 'paused' );
ashbsb_check( false !== strpos( $ashbsb_box( $ashbsb_paused ), 'Card, charged automatically' ), 'box: paused subscription still shows the Payment row' );
$ashbsb_ended = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_ended->move_to( 'cancelled' );
ashbsb_check( false === strpos( $ashbsb_box( Subscription::get( $ashbsb_ended->id() ) ), 'charged automatically' ), 'box: no Payment row once cancelled' );

// A renewal paid on the site with a different card: renewals use that card from now on, and the box agrees.
$ashbsb_new_card = $ashbsb_sub_for( 'stripe_ashbsbtest' );
$ashbsb_renewal  = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_renewal->set_payment_method( 'stripe_ashbsbtest' );
$ashbsb_renewal->update_meta_data( Subscription::PARENT, (string) $ashbsb_new_card->id() );
WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $ashbsb_renewal, 'cus_ready' );
WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $ashbsb_renewal, 'pm_second' );
$ashbsb_renewal->save();
StripeGateway::remember_card( $ashbsb_renewal->get_id() );
$ashbsb_new_card = Subscription::get_fresh( $ashbsb_new_card->id() );
ashbsb_check( 'pm_second' === WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $ashbsb_new_card->order() ), 'the new card is remembered on the first order' );
ashbsb_check( '' === StripeGateway::renewal_reason( $ashbsb_new_card ) && false !== strpos( $ashbsb_box( $ashbsb_new_card ), 'Card, charged automatically' ), 'new card: still charged automatically' );

// Another plugin forcing invoices: the box says so rather than guessing.
$ashbsb_force = static function () {
	return new ManualPayer();
};
add_filter( 'ashbsb_payer', $ashbsb_force, 99 );
ashbsb_check( false !== strpos( $ashbsb_box( $ashbsb_card ), 'Another plugin chose invoice payments.' ), 'box: payer forced to invoices by another plugin' );
remove_filter( 'ashbsb_payer', $ashbsb_force, 99 );

// Leave nothing live behind: later scripts sweep every due subscription.
foreach ( $GLOBALS['ashbsb_made'] as $ashbsb_made_id ) {
	$ashbsb_made_sub = Subscription::get_fresh( (int) $ashbsb_made_id );
	if ( null !== $ashbsb_made_sub && ! \Ashbi\Subscriptions\Domain\Status::is_ended( $ashbsb_made_sub->status() ) ) {
		$ashbsb_made_sub->move_to( 'cancelled' );
	}
}

echo "Ready to renew: reasons, checklist and box passed.\n";
