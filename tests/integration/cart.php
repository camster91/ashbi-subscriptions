<?php
/**
 * Integration: cart rules, prices and terms.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Product\AdminFields;

require __DIR__ . '/helpers.php';

wc_load_cart();
$ashbsb_cart = WC()->cart;

$ashbsb_make = static function ( array $plan, string $price = '22' ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 'Cart test' );
	$p->set_regular_price( $price );
	AdminFields::save_from( $p, $plan );
	return $p->save();
};
$ashbsb_reset = static function () use ( $ashbsb_cart ): void {
	$ashbsb_cart->empty_cart();
	wc_clear_notices();
};
$ashbsb_errors = static fn(): string => implode( ' | ', array_map( static fn( $n ) => is_array( $n ) ? $n['notice'] : (string) $n, wc_get_notices( 'error' ) ) );
$ashbsb_line   = static function () use ( $ashbsb_cart ): array {
	$items = $ashbsb_cart->get_cart();
	return reset( $items );
};

$ashbsb_id = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week', '1_month' ), 'ashbsb_discount' => '10' ) );

// Subscribe price, applied once however often totals run.
$ashbsb_reset();
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) ), 'subscription added' );
ashbsb_check( '2_week' === ( $ashbsb_line()['ashbsb']['frequency'] ?? '' ), 'frequency on the cart item' );
ashbsb_check( ! isset( $ashbsb_line()['ashbsb_frequency'] ), 'raw request key removed' );
$ashbsb_cart->calculate_totals();
$ashbsb_cart->calculate_totals();
$ashbsb_cart->calculate_totals();
ashbsb_check( 19.8 === round( (float) $ashbsb_line()['line_subtotal'], 2 ), 'discount applied once, got ' . $ashbsb_line()['line_subtotal'] );
ashbsb_check( '2_week' === CartRules::frequency_of( $ashbsb_cart ) && CartRules::has_subscription( $ashbsb_cart ), 'cart frequency' );

// Terms on the line.
$ashbsb_data = implode( ' ', wp_list_pluck( CartRules::item_data( array(), $ashbsb_line() ), 'value' ) );
ashbsb_check( false !== strpos( $ashbsb_data, 'every 2 weeks until you cancel' ), 'terms on the line: ' . $ashbsb_data );
ashbsb_check( false !== strpos( $ashbsb_data, '19.80' ), 'renewal amount in the terms' );

// A different frequency is refused and the first one kept; the same one is fine.
ashbsb_check( false === $ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) ), 'second frequency refused' );
ashbsb_check( false !== strpos( $ashbsb_errors(), 'already has a subscription' ), 'clear notice: ' . $ashbsb_errors() );
ashbsb_check( '2_week' === CartRules::frequency_of( $ashbsb_cart ) && 1 === count( $ashbsb_cart->get_cart() ), 'first one kept' );
wc_clear_notices();
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) ), 'same frequency allowed' );

// One-time purchase alongside.
ashbsb_check( false !== $ashbsb_cart->add_to_cart( $ashbsb_id, 1 ), 'one-time added' );
$ashbsb_cart->calculate_totals();
$ashbsb_one = array_values( array_filter( $ashbsb_cart->get_cart(), static fn( $i ) => ! isset( $i['ashbsb'] ) ) );
ashbsb_check( 1 === count( $ashbsb_one ) && 22.0 === round( (float) $ashbsb_one[0]['line_subtotal'], 2 ), 'one-time at full price' );
ashbsb_check( true === CartRules::registration_required( false ), 'account required with a subscription' );

// Guests with only one-time items.
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_id, 1 );
ashbsb_check( false === CartRules::registration_required( false ), 'no account needed for one-time only' );
ashbsb_check( ! CartRules::has_subscription( $ashbsb_cart ), 'no subscription' );

// Tampered or un-offered frequencies.
foreach ( array( '9_week', '1_month; x', '1_year', '' ) as $ashbsb_bad ) {
	$ashbsb_reset();
	ashbsb_check( false === $ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => $ashbsb_bad ) ), 'refused: ' . $ashbsb_bad );
	ashbsb_check( 0 === count( $ashbsb_cart->get_cart() ), 'nothing added for ' . $ashbsb_bad );
}

// Product without a plan cannot be subscribed.
$ashbsb_plain = $ashbsb_make( array() );
$ashbsb_reset();
ashbsb_check( false === $ashbsb_cart->add_to_cart( $ashbsb_plain, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) ), 'no plan, no subscription' );

// Trial: free today, terms say so.
$ashbsb_trial = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_discount' => '10', 'ashbsb_trial_days' => '14' ) );
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_trial, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) );
$ashbsb_cart->calculate_totals();
ashbsb_check( 0.0 === round( (float) $ashbsb_line()['line_subtotal'], 2 ), 'trial is free today' );
$ashbsb_data = implode( ' ', wp_list_pluck( CartRules::item_data( array(), $ashbsb_line() ), 'value' ) );
ashbsb_check( 0 === strpos( $ashbsb_data, 'Free for 14 days, then' ) && false !== strpos( $ashbsb_data, '19.80' ), 'trial terms: ' . $ashbsb_data );

// Side door: a merged cart holding two frequencies blocks checkout.
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_contents        = $ashbsb_cart->get_cart();
$ashbsb_copy            = $ashbsb_line();
$ashbsb_copy['ashbsb']  = array( 'frequency' => '1_month' );
$ashbsb_copy['key']     = 'ashbsbsidedoor';
$ashbsb_contents['ashbsbsidedoor'] = $ashbsb_copy;
$ashbsb_cart->set_cart_contents( $ashbsb_contents );
CartRules::check_cart();
ashbsb_check( '' !== $ashbsb_errors(), 'mixed frequencies block checkout' );

// Product changed after it was added.
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
$ashbsb_edit = wc_get_product( $ashbsb_id );
AdminFields::save_from( $ashbsb_edit, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_discount' => '10' ) );
$ashbsb_edit->save();
CartRules::check_cart();
ashbsb_check( '' !== $ashbsb_errors(), 'removed frequency blocks checkout' );
wc_clear_notices();
CartRules::check_cart();
ashbsb_check( '' !== $ashbsb_errors(), 'still blocked on the next check' );

// Classic checkout terms.
$ashbsb_reset();
$ashbsb_cart->add_to_cart( $ashbsb_id, 1, 0, array(), array( 'ashbsb_frequency' => '1_month' ) );
$ashbsb_cart->calculate_totals();
ob_start();
CartRules::print_checkout_terms();
$ashbsb_terms = ob_get_clean();
ashbsb_check( false !== strpos( $ashbsb_terms, 'every month until you cancel' ) && false !== strpos( $ashbsb_terms, 'ashbsb-terms' ), 'classic checkout terms: ' . $ashbsb_terms );

$ashbsb_reset();
echo "OK cart\n";
