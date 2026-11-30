<?php
/**
 * Integration: review fixes for selling — account creation on default stores, tax-aware prices and terms,
 * one trial length per cart, request fields only for their own product, session prices, block checkout (Store API).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Product\BuyBox;
use Ashbi\Subscriptions\Product\Plan;

require __DIR__ . '/helpers.php';

wp_set_current_user( 0 );
wc_load_cart();
$ashbsb_cart = WC()->cart;

$ashbsb_make = static function ( array $plan, string $price = '22', bool $virtual = true ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 'Checkout test' );
	$p->set_regular_price( $price );
	$p->set_virtual( $virtual );
	AdminFields::save_from( $p, $plan );
	return $p->save();
};
$ashbsb_reset = static function () use ( $ashbsb_cart ): void {
	$ashbsb_cart->empty_cart();
	wc_clear_notices();
	$_POST    = array();
	$_REQUEST = array();
};
$ashbsb_errors = static fn(): string => implode( ' | ', array_map( static fn( $n ) => is_array( $n ) ? $n['notice'] : (string) $n, wc_get_notices( 'error' ) ) );
$ashbsb_terms  = static function () use ( $ashbsb_cart ): string {
	$out = '';
	foreach ( $ashbsb_cart->get_cart() as $item ) {
		$out .= implode( ' ', wp_list_pluck( CartRules::item_data( array(), $item ), 'value' ) );
	}
	return $out;
};
$ashbsb_plan2w = array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week', '1_month' ), 'ashbsb_discount' => '10' );

// 1. Default store (sign-up at checkout off): a subscription turns account creation on, so guests can still buy.
update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
update_option( 'woocommerce_enable_guest_checkout', 'yes' );
$ashbsb_sub = $ashbsb_make( $ashbsb_plan2w );
$ashbsb_reset();
ashbsb_check( ! WC()->checkout()->is_registration_enabled(), 'sign-up off for a plain cart' );
$ashbsb_cart->add_to_cart( $ashbsb_sub, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
ashbsb_check( WC()->checkout()->is_registration_required(), 'account required with a subscription' );
ashbsb_check( WC()->checkout()->is_registration_enabled(), 'account creation turned on with a subscription' );

// 1b. Block checkout (Store API): a guest gets an account and an order on a default store.
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash' ) );
WC()->payment_gateways()->init();
$ashbsb_cart->calculate_totals();
$ashbsb_get = rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
ashbsb_check( false !== strpos( wp_json_encode( $ashbsb_get->get_data()['items'][0]['item_data'] ?? array() ), 'every 2 weeks until you cancel' ), 'block cart shows the terms' );
$ashbsb_req  = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
$ashbsb_addr = array( 'first_name' => 'G', 'last_name' => 'U', 'address_1' => '1 St', 'city' => 'Toronto', 'state' => 'ON', 'postcode' => 'M5V 1A1', 'country' => 'CA', 'email' => 'guest' . wp_rand() . '@example.com', 'phone' => '' );
$ashbsb_req->set_header( 'content-type', 'application/json' );
$ashbsb_req->set_body( wp_json_encode( array( 'billing_address' => $ashbsb_addr, 'shipping_address' => $ashbsb_addr, 'payment_method' => 'cod' ) ) );
$ashbsb_res = rest_do_request( $ashbsb_req );
$ashbsb_dat = $ashbsb_res->get_data();
ashbsb_check( 200 === $ashbsb_res->get_status(), 'guest block checkout succeeds, got ' . $ashbsb_res->get_status() . ' ' . wp_json_encode( $ashbsb_dat['code'] ?? '' ) );
ashbsb_check( wc_get_order( (int) $ashbsb_dat['order_id'] )->get_customer_id() > 0, 'block checkout created the account' );
wp_set_current_user( 0 );

// 1c. Store API refuses a cart with two schedules (409) and a product whose subscription was turned off.
$ashbsb_reset();
$ashbsb_other = $ashbsb_make( $ashbsb_plan2w );
$ashbsb_cart->add_to_cart( $ashbsb_sub, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_cart->add_to_cart( $ashbsb_other, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_off = wc_get_product( $ashbsb_other );
AdminFields::save_from( $ashbsb_off, array() );
$ashbsb_off->save();
$ashbsb_res = rest_do_request( $ashbsb_req );
ashbsb_check( $ashbsb_res->get_status() >= 400, 'block checkout blocked when a subscription was turned off, got ' . $ashbsb_res->get_status() );
wc_clear_notices();
CartRules::check_cart();
ashbsb_check( false !== strpos( $ashbsb_errors(), 'no longer offered' ), 'turned-off product named in the notice' );
AdminFields::save_from( $ashbsb_off, $ashbsb_plan2w );
$ashbsb_off->save();

// 2. Tax: prices entered without tax, shown with 13% tax. Buy box, line and terms agree.
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'no' );
update_option( 'woocommerce_tax_display_cart', 'incl' );
update_option( 'woocommerce_tax_display_shop', 'incl' );
update_option( 'woocommerce_default_country', 'CA:ON' );
update_option( 'woocommerce_tax_based_on', 'base' );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'CA', 'tax_rate' => '13.0000', 'tax_rate_name' => 'HST', 'tax_rate_priority' => 1, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => '' ) );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );
$ashbsb_reset();
$ashbsb_prod = wc_get_product( $ashbsb_sub );
$ashbsb_box  = wp_strip_all_tags( BuyBox::html( $ashbsb_prod, Plan::for_product( $ashbsb_prod ) ) );
ashbsb_check( false !== strpos( $ashbsb_box, '24.86' ) && false !== strpos( $ashbsb_box, '22.37' ), 'buy box shows prices with tax: ' . $ashbsb_box );
$ashbsb_cart->add_to_cart( $ashbsb_sub, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_cart->calculate_totals();
ashbsb_check( false !== strpos( $ashbsb_terms(), '22.37 every 2 weeks' ), 'terms state the amount with tax: ' . $ashbsb_terms() );
update_option( 'woocommerce_calc_taxes', 'no' );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );

// 2b. Shipped products say "plus shipping".
$ashbsb_shipped = $ashbsb_make( $ashbsb_plan2w, '22', false );
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_shipped, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
ashbsb_check( false !== strpos( $ashbsb_terms(), '19.80 plus shipping every 2 weeks' ), 'shipped terms: ' . $ashbsb_terms() );

// 3. One trial length per cart: a trial item and a no-trial item can't share an order.
$ashbsb_trial = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_trial_days' => '14' ) );
$ashbsb_plain = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ) ) );
$ashbsb_reset();
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_trial, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) ), 'trial added' );
ashbsb_check( false === $ashbsb_cart->add_to_cart( $ashbsb_plain, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) ), 'no-trial refused next to a trial' );
ashbsb_check( false !== strpos( $ashbsb_errors(), 'free trial' ), 'trial notice: ' . $ashbsb_errors() );
ashbsb_check( 1 === count( $ashbsb_cart->get_cart() ), 'cart keeps the trial item only' );
// Side door (merged persistent cart): checkout blocked.
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_trial, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) );
$ashbsb_contents = $ashbsb_cart->get_cart();
$ashbsb_contents['side-door'] = array( 'key' => 'side-door', 'product_id' => $ashbsb_plain, 'variation_id' => 0, 'variation' => array(), 'quantity' => 1, 'data' => wc_get_product( $ashbsb_plain ), 'data_hash' => '', 'ashbsb' => array( 'frequency' => '1_month' ) );
$ashbsb_cart->set_cart_contents( $ashbsb_contents );
CartRules::check_cart();
ashbsb_check( false !== strpos( $ashbsb_errors(), 'free trial' ), 'mixed trials blocked at checkout' );

// 4. The buy box fields belong to their own product only.
$ashbsb_gift = $ashbsb_make( array(), '0' );
$ashbsb_reset();
$_POST = array( 'ashbsb_purchase' => 'subscribe', 'ashbsb_frequency' => '2_week', 'ashbsb_product' => (string) $ashbsb_sub );
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_gift, 1 ), 'a gift added in the same request is not refused' );
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_other, 1 ), 'another subscribable product added in the same request' );
$ashbsb_subs = 0;
foreach ( $ashbsb_cart->get_cart() as $ashbsb_item ) {
	$ashbsb_subs += isset( $ashbsb_item['ashbsb'] ) ? 1 : 0;
}
ashbsb_check( 0 === $ashbsb_subs, 'neither became a subscription' );
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_sub, 1 ), 'the chosen product added' );
ashbsb_check( 1 === count( array_filter( $ashbsb_cart->get_cart(), static fn( $i ) => isset( $i['ashbsb'] ) ) ), 'only the chosen product is a subscription' );
$_POST = array( 'ashbsb_purchase' => array( 'x' ), 'ashbsb_frequency' => array( 'y' ), 'ashbsb_product' => (string) $ashbsb_sub );
ashbsb_check( false === $ashbsb_cart->add_to_cart( $ashbsb_sub, 1 ) || true, 'array input does not fatal' );

// 5. Prices are right straight after a session reload, before totals run (mini-cart).
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_sub, 2, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_cart->calculate_totals();
WC()->session->set( 'cart', $ashbsb_cart->get_cart_for_session() );
$ashbsb_cart->set_cart_contents( array() );
$ashbsb_cart->get_cart_from_session();
foreach ( $ashbsb_cart->get_cart() as $ashbsb_item ) {
	ashbsb_check( 19.8 === (float) $ashbsb_item['data']->get_price(), 'reloaded line price is the subscribe price, got ' . $ashbsb_item['data']->get_price() );
}

// 7. Frequency pills are hidden until "Subscribe" is chosen.
$ashbsb_css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/buybox.css' );
ashbsb_check( false !== strpos( $ashbsb_css, ':has(input[value="one_time"]:checked)' ) && (bool) preg_match( '/one_time"\]:checked\)\)\s*:where\(\.ashbsb-buybox__frequencies\)\s*\{\s*display:\s*none/', $ashbsb_css ), 'pills hidden while one-time is selected' );

$ashbsb_reset();
echo "OK checkout\n";
