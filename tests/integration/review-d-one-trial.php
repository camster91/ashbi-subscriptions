<?php
/**
 * Integration (review I3): one free trial per customer. A shopper whose account or billing email already had a
 * subscription with a free trial pays from day one, and is told so. The ashbsb_allow_repeat_trial filter allows
 * repeat trials.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc = new DateTimeZone( 'UTC' );
$ashbsb_tag = (string) wp_rand();
$ashbsb_p   = new WC_Product_Simple();
$ashbsb_p->set_name( 'One trial' );
$ashbsb_p->set_regular_price( '20' );
$ashbsb_p->set_virtual( true );
AdminFields::save_from( $ashbsb_p, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_trial_days' => '14' ) );
$ashbsb_trial = $ashbsb_p->save();

// An earlier subscription with a free trial, for a customer account and billing email.
$ashbsb_had_trial = static function ( int $customer, string $email ) use ( $ashbsb_trial, $ashbsb_utc ): void {
	$o = wc_create_order( array( 'customer_id' => $customer ) );
	$o->set_billing_email( $email );
	$line = $o->get_item( $o->add_product( wc_get_product( $ashbsb_trial ), 1, array( 'subtotal' => 0, 'total' => 0 ) ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->save();
	$o->save();
	$end = new DateTimeImmutable( '+14 days', $ashbsb_utc );
	Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $end->format( 'j' ), 'trial', $end, 'T', $end );
};

wc_load_cart();
$ashbsb_cart = WC()->cart;
$ashbsb_fill = static function () use ( $ashbsb_cart, $ashbsb_trial ): float {
	$ashbsb_cart->empty_cart();
	wc_clear_notices();
	$ashbsb_cart->add_to_cart( $ashbsb_trial, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) );
	$ashbsb_cart->calculate_totals();
	$items = $ashbsb_cart->get_cart();
	return round( (float) reset( $items )['line_subtotal'], 2 );
};
$ashbsb_notices = static fn(): string => implode( ' | ', array_map( static fn( $n ) => is_array( $n ) ? $n['notice'] : (string) $n, array_merge( wc_get_notices( 'notice' ), wc_get_notices( 'error' ) ) ) );

// Guest, new email: free trial.
wp_set_current_user( 0 );
WC()->customer = new WC_Customer( 0, true );
WC()->customer->set_billing_email( 'new-' . $ashbsb_tag . '@example.com' );
ashbsb_check( 0.0 === $ashbsb_fill(), 'new customer: trial is free today' );
ashbsb_check( 0 === strpos( CartRules::terms_for_cart( $ashbsb_cart ), 'Free for 14 days' ), 'new customer: trial terms' );

// Guest whose billing email already had a trial: charged from day one, with a notice.
$ashbsb_used = 'used-' . $ashbsb_tag . '@example.com';
$ashbsb_had_trial( 0, $ashbsb_used );
WC()->customer->set_billing_email( $ashbsb_used );
ashbsb_check( 20.0 === $ashbsb_fill(), 'email had a trial: charged today, got ' . $ashbsb_cart->get_subtotal() );
ashbsb_check( false === strpos( CartRules::terms_for_cart( $ashbsb_cart ), 'Free for' ), 'email had a trial: terms without a trial: ' . CartRules::terms_for_cart( $ashbsb_cart ) );
CartRules::check_cart();
ashbsb_check( false !== stripos( $ashbsb_notices(), 'free trial' ), 'email had a trial: shopper told, got ' . $ashbsb_notices() );
ashbsb_check( array() === wc_get_notices( 'error' ), 'a notice, not an error: checkout still allowed' );

// Logged-in customer whose account had a trial (under another email): charged from day one.
$ashbsb_user = wp_insert_user( array( 'user_login' => 'onetrial' . $ashbsb_tag, 'user_pass' => wp_generate_password(), 'user_email' => 'acct-' . $ashbsb_tag . '@example.com', 'role' => 'customer' ) );
$ashbsb_had_trial( $ashbsb_user, 'other-' . $ashbsb_tag . '@example.com' );
wp_set_current_user( $ashbsb_user );
WC()->customer = new WC_Customer( $ashbsb_user, true );
WC()->customer->set_billing_email( 'acct-' . $ashbsb_tag . '@example.com' );
ashbsb_check( 20.0 === $ashbsb_fill(), 'account had a trial: charged today' );

// The filter allows repeat trials.
add_filter( 'ashbsb_allow_repeat_trial', '__return_true' );
ashbsb_check( 0.0 === $ashbsb_fill(), 'filter on: trial again' );
remove_filter( 'ashbsb_allow_repeat_trial', '__return_true' );

// Classic checkout: the email typed at checkout counts too, even if the cart was priced for another one.
wp_set_current_user( 0 );
WC()->customer = new WC_Customer( 0, true );
WC()->customer->set_billing_email( 'fresh-' . $ashbsb_tag . '@example.com' );
ashbsb_check( 0.0 === $ashbsb_fill(), 'setup: priced with a trial for the session email' );
$ashbsb_errors = new WP_Error();
do_action( 'woocommerce_after_checkout_validation', array( 'billing_email' => $ashbsb_used ), $ashbsb_errors );
ashbsb_check( $ashbsb_errors->has_errors() && false !== stripos( implode( ' ', $ashbsb_errors->get_error_messages() ), 'free trial' ), 'checkout with a used email is stopped and explained' );
$ashbsb_cart->calculate_totals();
$ashbsb_items = $ashbsb_cart->get_cart();
ashbsb_check( 20.0 === round( (float) reset( $ashbsb_items )['line_subtotal'], 2 ), 'cart now shows the full price for that email' );
$ashbsb_again = new WP_Error();
do_action( 'woocommerce_after_checkout_validation', array( 'billing_email' => $ashbsb_used ), $ashbsb_again );
ashbsb_check( ! $ashbsb_again->has_errors(), 'placing the order again at the full price goes through' );

$ashbsb_cart->empty_cart();
wc_clear_notices();
wp_set_current_user( 0 );
echo "OK review-d-one-trial\n";
