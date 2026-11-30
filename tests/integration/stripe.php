<?php
/**
 * Integration: the Stripe adapter — availability and version checks, card saving, copying the saved card,
 * reading the charge outcome — using a stand-in gateway with the Stripe plugin's method names (no network).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\ManualPayer;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_check( defined( 'WC_STRIPE_VERSION' ) && class_exists( 'WC_Stripe_Order_Helper' ), 'the WooCommerce Stripe plugin is active for this test' );

// A stand-in gateway with the Stripe plugin's renewal methods. Its outcome is set per test.
if ( ! class_exists( 'Ashbsb_Test_Stripe_Gateway' ) ) {
	class Ashbsb_Test_Stripe_Gateway extends WC_Payment_Gateway { // phpcs:ignore
		public static string $outcome = 'paid';
		public static array $charged  = array();
		public function __construct() {
			$this->id      = 'stripe_ashbsbtest';
			$this->enabled = 'yes';
			$this->title   = 'Test card';
		}
		public function prepare_order_source( $order = null ) {
			return (object) array( 'customer' => WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( $order ) );
		}
		public function process_subscription_payment( $amount, $renewal_order, $retry = true, $previous_error = false ) {
			self::$charged[] = array( $renewal_order->get_id(), $amount, WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $renewal_order ) );
			if ( 'paid' === self::$outcome ) {
				$renewal_order->payment_complete( 'ch_test' );
			} elseif ( 'auth' === self::$outcome ) {
				do_action( 'wc_gateway_stripe_process_payment_authentication_required', $renewal_order, null );
				$renewal_order->update_status( 'failed', 'awaiting authentication' );
			} elseif ( 'delayed' === self::$outcome ) {
				$renewal_order->update_status( 'pending' );
			} else {
				$renewal_order->update_status( 'failed', 'card declined' );
			}
		}
	}
}
add_filter(
	'woocommerce_payment_gateways',
	static function ( $g ) {
		$g[] = 'Ashbsb_Test_Stripe_Gateway';
		return $g;
	}
);
WC()->payment_gateways()->init();

// Version and method checks.
ashbsb_check( StripeGateway::supports_version( '9.0.0' ) && StripeGateway::supports_version( '11.2.0' ) && ! StripeGateway::supports_version( '8.9.9' ), 'needs Stripe 9.0 or newer' );
ashbsb_check( StripeGateway::is_stripe( 'stripe' ) && StripeGateway::is_stripe( 'stripe_sepa' ) && ! StripeGateway::is_stripe( 'cheque' ) && ! StripeGateway::is_stripe( 'stripey' ), 'stripe method ids' );
ashbsb_check( StripeGateway::available( 'stripe_ashbsbtest' ), 'stand-in gateway available' );
ashbsb_check( ! StripeGateway::available( 'stripe_missing' ) && ! StripeGateway::available( 'cheque' ), 'unknown or non-Stripe methods are not' );

// Card saving is forced for subscription orders only.
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Stripe test' );
$ashbsb_prod->set_regular_price( '22' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_parent = static function ( string $method ) use ( $ashbsb_prod ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'stripe@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $o, 'cus_test123' );
	WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $o, 'pm_test456' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) ), 'T' );
};
$ashbsb_sub   = $ashbsb_parent( 'stripe_ashbsbtest' );
$ashbsb_plain = wc_create_order( array( 'customer_id' => 1 ) );
wp_set_current_user( 1 );
ashbsb_check( true === apply_filters( 'wc_stripe_force_save_payment_method', false, $ashbsb_sub->id() ), 'subscription order: card saved' );
ashbsb_check( false === apply_filters( 'wc_stripe_force_save_payment_method', false, $ashbsb_plain->get_id() ), 'plain order: left alone' );
wp_set_current_user( 0 );

// The payer: Stripe renewals charge automatically; others stay manual.
ashbsb_check( Runner::payer( $ashbsb_sub ) instanceof AutoPayer, 'Stripe subscription: automatic payer' );
ashbsb_check( Runner::payer( $ashbsb_parent( 'cheque' ) ) instanceof ManualPayer, 'cheque subscription: manual payer' );
ashbsb_check( Runner::payer( $ashbsb_parent( 'stripe_missing' ) ) instanceof ManualPayer, 'Stripe method without its gateway: manual fallback' );

// Paid: the saved card is copied and charged once; the subscription carries on.
$GLOBALS['ashbsb_mail'] = array();
add_filter(
	'pre_wp_mail',
	static function ( $r, $atts ) {
		$GLOBALS['ashbsb_mail'][] = $atts;
		return true;
	},
	10,
	2
);
Ashbsb_Test_Stripe_Gateway::$outcome = 'paid';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_ren = Runner::run( $ashbsb_sub->id() );
ashbsb_check( $ashbsb_ren instanceof WC_Order && wc_get_order( $ashbsb_ren->get_id() )->is_paid(), 'renewal charged and paid' );
ashbsb_check( 1 === count( Ashbsb_Test_Stripe_Gateway::$charged ) && 'pm_test456' === Ashbsb_Test_Stripe_Gateway::$charged[0][2] && 19.8 === (float) Ashbsb_Test_Stripe_Gateway::$charged[0][1], 'charged once, with the saved card, for the renewal total' );
ashbsb_check( 'cus_test123' === WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( wc_get_order( $ashbsb_ren->get_id() ) ), 'Stripe customer copied' );
ashbsb_check( array() === array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'order' ) && false === stripos( (string) $m['subject'], 'receipt' ) && false !== stripos( (string) $m['message'], 'pay for this order' ) ), 'no manual invoice for an automatic renewal' );

// The bank asks for approval: the customer gets the pay link.
$ashbsb_auth = $ashbsb_parent( 'stripe_ashbsbtest' );
Ashbsb_Test_Stripe_Gateway::$outcome = 'auth';
$GLOBALS['ashbsb_mail'] = array();
$ashbsb_ar = Runner::run( $ashbsb_auth->id() );
$ashbsb_need = array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'approve' ) );
ashbsb_check( 1 === count( $ashbsb_need ), 'action needed email sent, mails: ' . wp_json_encode( array_column( $GLOBALS['ashbsb_mail'], 'subject' ) ) );
ashbsb_check( 1 === preg_match( '#order-pay[/=]' . $ashbsb_ar->get_id() . '\b#', (string) current( $ashbsb_need )['message'] ), 'with the pay link' );

// Delayed by the bank: left pending, noted, nothing else.
$ashbsb_del = $ashbsb_parent( 'stripe_ashbsbtest' );
Ashbsb_Test_Stripe_Gateway::$outcome = 'delayed';
$ashbsb_dr = Runner::run( $ashbsb_del->id() );
ashbsb_check( 'pending' === wc_get_order( $ashbsb_dr->get_id() )->get_status(), 'delayed charge left pending' );

// Declined: the failure is handed on (retries are Task 3).
$GLOBALS['ashbsb_failed_handed'] = 0;
add_action( 'ashbsb_renewal_failed', static function () { $GLOBALS['ashbsb_failed_handed']++; } );
$ashbsb_dec = $ashbsb_parent( 'stripe_ashbsbtest' );
Ashbsb_Test_Stripe_Gateway::$outcome = 'failed';
Runner::run( $ashbsb_dec->id() );
ashbsb_check( 1 === $GLOBALS['ashbsb_failed_handed'], 'a declined charge is handed to the retry logic once' );

echo "OK stripe\n";
