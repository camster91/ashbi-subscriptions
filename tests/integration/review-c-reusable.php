<?php
/**
 * Integration (review I1): only Stripe payment methods that can be charged again later (cards, SEPA, or a saved
 * reusable payment method) renew automatically. One-off methods such as Klarna, Afterpay or iDEAL renew manually,
 * and are not offered at checkout when the cart has a subscription.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\ManualPayer;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

ashbsb_use_test_bnpl();
add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_h    = WC_Stripe_Order_Helper::get_instance();
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Reusable test' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
AdminFields::save_from( $ashbsb_prod, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ) ) );
$ashbsb_prod->save();
$ashbsb_new = static function ( string $method, string $source = 'pm_reuse' ) use ( $ashbsb_prod, $ashbsb_h ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'reusable@example.com' );
	$o->set_payment_method( $method );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	$ashbsb_h->update_stripe_customer_id( $o, 'cus_reuse' );
	$ashbsb_h->update_stripe_source_id( $o, $source );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) ), 'T' );
};

// Payer choice.
ashbsb_check( Runner::payer( $ashbsb_new( 'stripe_ashbsbtest' ) ) instanceof AutoPayer, 'reusable method (card): automatic' );
$ashbsb_bnpl = $ashbsb_new( 'stripe_ashbsbbnpl', 'pm_one_off' );
ashbsb_check( Runner::payer( $ashbsb_bnpl ) instanceof ManualPayer, 'one-off method (pay later): manual' );

// A one-off method's renewal is never charged; the customer gets the invoice instead.
Ashbsb_Test_Stripe_Gateway::$outcome = 'paid';
Ashbsb_Test_Stripe_Gateway::$charged = array();
$ashbsb_ren = Runner::run( $ashbsb_bnpl->id() );
ashbsb_check( $ashbsb_ren instanceof WC_Order && array() === Ashbsb_Test_Stripe_Gateway::$charged, 'one-off method: no charge attempt' );
ashbsb_check( 'pending' === wc_get_order( $ashbsb_ren->get_id() )->get_status(), 'one-off method: invoice waiting for payment' );

// A one-off method whose payment was saved as a reusable method (iDEAL saved as SEPA): automatic.
$ashbsb_token = new WC_Payment_Token_CC();
$ashbsb_token->set_token( 'pm_saved_sepa' );
$ashbsb_token->set_gateway_id( 'stripe' );
$ashbsb_token->set_card_type( 'visa' );
$ashbsb_token->set_last4( '4242' );
$ashbsb_token->set_expiry_month( '12' );
$ashbsb_token->set_expiry_year( '2099' );
$ashbsb_token->set_user_id( 1 );
$ashbsb_token->save();
ashbsb_check( Runner::payer( $ashbsb_new( 'stripe_ashbsbbnpl', 'pm_saved_sepa' ) ) instanceof AutoPayer, 'saved reusable payment method on the order: automatic' );

// Checkout: one-off Stripe methods are hidden when the cart has a subscription, and only then.
wc_load_cart();
$ashbsb_cart = WC()->cart;
$ashbsb_all  = WC()->payment_gateways()->payment_gateways();
$ashbsb_ids  = static fn(): array => array_keys( (array) apply_filters( 'woocommerce_available_payment_gateways', $ashbsb_all ) );
$ashbsb_cart->empty_cart();
$ashbsb_cart->add_to_cart( $ashbsb_prod->get_id(), 1 );
ashbsb_check( in_array( 'stripe_ashbsbbnpl', $ashbsb_ids(), true ), 'one-time cart: pay later offered' );
$ashbsb_cart->empty_cart();
$ashbsb_cart->add_to_cart( $ashbsb_prod->get_id(), 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) );
ashbsb_check( ! in_array( 'stripe_ashbsbbnpl', $ashbsb_ids(), true ), 'subscription cart: pay later hidden' );
ashbsb_check( in_array( 'stripe_ashbsbtest', $ashbsb_ids(), true ), 'subscription cart: card still offered' );
ashbsb_check( in_array( 'cheque', array_keys( $ashbsb_all ), true ) ? in_array( 'cheque', $ashbsb_ids(), true ) : true, 'subscription cart: other methods untouched' );
$ashbsb_cart->empty_cart();

echo "OK review-c-reusable\n";
