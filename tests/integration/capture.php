<?php
/**
 * Integration: the cart's subscription choice is saved on the order at checkout (classic and Store API).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Checkout\OrderCapture;
use Ashbi\Subscriptions\Product\AdminFields;

require __DIR__ . '/helpers.php';

$ashbsb_user = wp_insert_user( array( 'user_login' => 'capture' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'capture' . wp_rand() . '@example.com', 'role' => 'customer' ) );
wp_set_current_user( $ashbsb_user );
wc_load_cart();
WC()->customer = new WC_Customer( $ashbsb_user, true );
$ashbsb_cart = WC()->cart;
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash' ) );
WC()->payment_gateways()->init();
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

$ashbsb_make = static function ( array $plan, string $price = '22' ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 'Capture test' );
	$p->set_regular_price( $price );
	$p->set_virtual( true );
	AdminFields::save_from( $p, $plan );
	return $p->save();
};
$ashbsb_sub   = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week' ), 'ashbsb_discount' => '10' ) );
$ashbsb_once  = $ashbsb_make( array(), '5' );
$ashbsb_trial = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_trial_days' => '14' ) );
$ashbsb_addr  = array( 'first_name' => 'C', 'last_name' => 'U', 'address_1' => '1 St', 'city' => 'Toronto', 'state' => 'ON', 'postcode' => 'M5V 1A1', 'country' => 'CA', 'email' => 'capture@example.com', 'phone' => '' );

$ashbsb_fill = static function ( array $lines ) use ( $ashbsb_cart ): string {
	$ashbsb_cart->empty_cart();
	foreach ( $lines as $line ) {
		$ashbsb_cart->add_to_cart( $line[0], 1, 0, array(), $line[1] ? array( 'ashbsb_frequency' => $line[1] ) : array() );
	}
	$ashbsb_cart->calculate_totals();
	return CartRules::terms_for_cart( $ashbsb_cart );
};
$ashbsb_classic = static function (): WC_Order {
	$data = array( 'payment_method' => 'cod', 'billing_email' => 'capture@example.com', 'billing_first_name' => 'C', 'billing_last_name' => 'U', 'billing_country' => 'CA' );
	$id   = WC()->checkout()->create_order( $data );
	ashbsb_check( is_int( $id ), 'classic order created: ' . ( is_wp_error( $id ) ? $id->get_error_message() : '' ) );
	return wc_get_order( $id );
};
$ashbsb_store = static function () use ( $ashbsb_addr ): WC_Order {
	$req = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body( wp_json_encode( array( 'billing_address' => $ashbsb_addr, 'shipping_address' => $ashbsb_addr, 'payment_method' => 'cod' ) ) );
	$res = rest_do_request( $req );
	ashbsb_check( 200 === $res->get_status(), 'store api order created: ' . wp_json_encode( $res->get_data()['message'] ?? '' ) );
	return wc_get_order( (int) $res->get_data()['order_id'] );
};
$ashbsb_lines = static function ( WC_Order $order ): array {
	$out = array();
	foreach ( $order->get_items() as $item ) {
		$out[ $item->get_product_id() ] = (string) $item->get_meta( '_ashbsb_frequency' );
	}
	return $out;
};

foreach ( array( 'classic' => $ashbsb_classic, 'store api' => $ashbsb_store ) as $ashbsb_path => $ashbsb_checkout ) {
	$ashbsb_terms = $ashbsb_fill( array( array( $ashbsb_sub, '2_week' ), array( $ashbsb_once, null ) ) );
	ashbsb_check( false !== strpos( $ashbsb_terms, 'every 2 weeks until you cancel' ), "$ashbsb_path: cart terms: $ashbsb_terms" );
	$ashbsb_order = $ashbsb_checkout();
	$ashbsb_meta  = $ashbsb_lines( $ashbsb_order );
	ashbsb_check( '2_week' === $ashbsb_meta[ $ashbsb_sub ], "$ashbsb_path: subscription line carries its frequency" );
	foreach ( $ashbsb_order->get_items() as $ashbsb_item ) {
		if ( $ashbsb_sub === $ashbsb_item->get_product_id() ) {
			ashbsb_check( '19.8' === (string) $ashbsb_item->get_meta( '_ashbsb_unit_price' ), "$ashbsb_path: agreed unit price saved, got " . $ashbsb_item->get_meta( '_ashbsb_unit_price' ) );
		}
	}
	ashbsb_check( '' === $ashbsb_meta[ $ashbsb_once ], "$ashbsb_path: one-time line carries none" );
	ashbsb_check( '2_week' === OrderCapture::frequency_of( $ashbsb_order ), "$ashbsb_path: frequency_of" );
	ashbsb_check( $ashbsb_terms === $ashbsb_order->get_meta( '_ashbsb_checkout_terms' ), "$ashbsb_path: order keeps the exact terms shown, got " . $ashbsb_order->get_meta( '_ashbsb_checkout_terms' ) );
	ashbsb_check( '0' === (string) $ashbsb_order->get_meta( '_ashbsb_checkout_trial' ), "$ashbsb_path: no trial" );

	$ashbsb_fill( array( array( $ashbsb_trial, '1_month' ) ) );
	$ashbsb_trial_order = $ashbsb_checkout();
	ashbsb_check( '14' === (string) $ashbsb_trial_order->get_meta( '_ashbsb_checkout_trial' ), "$ashbsb_path: trial days kept" );
	$ashbsb_trial_item = current( $ashbsb_trial_order->get_items() );
	ashbsb_check( 0.0 === (float) $ashbsb_trial_item->get_total() && '22' === (string) $ashbsb_trial_item->get_meta( '_ashbsb_unit_price' ), "$ashbsb_path: trial line free today, renewal price saved" );

	$ashbsb_fill( array( array( $ashbsb_once, null ) ) );
	$ashbsb_plain = $ashbsb_checkout();
	ashbsb_check( '' === $ashbsb_plain->get_meta( '_ashbsb_checkout_terms' ) && null === OrderCapture::frequency_of( $ashbsb_plain ), "$ashbsb_path: plain order untouched" );
}

$ashbsb_cart->empty_cart();
wp_set_current_user( 0 );
// Internal line-item meta stays out of the admin order screen.
$ashbsb_hidden = apply_filters( 'woocommerce_hidden_order_itemmeta', array() );
ashbsb_check( in_array( '_ashbsb_frequency', $ashbsb_hidden, true ) && in_array( '_ashbsb_unit_price', $ashbsb_hidden, true ), 'line meta hidden in admin' );

echo "OK capture\n";
