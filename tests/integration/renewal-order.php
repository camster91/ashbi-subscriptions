<?php
/**
 * Integration: renewal orders are built from the parent, at the agreed price.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\RenewalFactory;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_due  = new DateTimeImmutable( '2027-02-14 10:00:00', $ashbsb_utc );
$ashbsb_user = wp_insert_user( array( 'user_login' => 'renew' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'renew' . wp_rand() . '@example.com', 'role' => 'customer' ) );

$ashbsb_mk = static function ( string $price, bool $virtual ): WC_Product_Simple {
	$p = new WC_Product_Simple();
	$p->set_name( 'Renewal test' );
	$p->set_regular_price( $price );
	$p->set_virtual( $virtual );
	$p->save();
	return $p;
};
$ashbsb_sub_product  = $ashbsb_mk( '22', false );
$ashbsb_once_product = $ashbsb_mk( '5', false );

// A parent order as checkout leaves it: one subscription line (agreed 19.80), one one-time line, shipping.
$ashbsb_parent = static function ( float $line_total = 19.8 ) use ( $ashbsb_user, $ashbsb_sub_product, $ashbsb_once_product, $ashbsb_due ): Subscription {
	$o = wc_create_order( array( 'customer_id' => $ashbsb_user ) );
	$o->set_address( array( 'first_name' => 'Rae', 'last_name' => 'New', 'address_1' => '1 King St', 'city' => 'Toronto', 'state' => 'ON', 'postcode' => 'M5V 1A1', 'country' => 'CA', 'email' => 'rae@example.com' ), 'billing' );
	$o->set_address( array( 'first_name' => 'Rae', 'last_name' => 'New', 'address_1' => '2 Queen St', 'city' => 'Toronto', 'state' => 'ON', 'postcode' => 'M5V 2B2', 'country' => 'CA' ), 'shipping' );
	$o->set_payment_method( 'cheque' );
	$o->set_payment_method_title( 'Cheque' );
	$o->set_currency( 'CAD' );
	$sub_item = $o->add_product( $ashbsb_sub_product, 2, array( 'subtotal' => $line_total * 2, 'total' => $line_total * 2 ) );
	$line     = $o->get_item( $sub_item ); // get_item() returns a new copy each call: change and save one copy.
	$line->update_meta_data( '_ashbsb_frequency', '2_week' );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	$o->add_product( $ashbsb_once_product, 1 );
	$ship = new WC_Order_Item_Shipping();
	$ship->set_props( array( 'method_title' => 'Flat rate', 'method_id' => 'flat_rate', 'instance_id' => 3, 'total' => '7' ) );
	$o->add_item( $ship );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'week', 2 ), 14, 'active', $ashbsb_due, 'T' );
};

$ashbsb_sub = $ashbsb_parent();
$ashbsb_ren = RenewalFactory::create( $ashbsb_sub, $ashbsb_due );
ashbsb_check( 'pending' === $ashbsb_ren->get_status() && 'ashbsb_renewal' === $ashbsb_ren->get_created_via(), 'pending renewal created by us' );
$ashbsb_lines = array_values( $ashbsb_ren->get_items() );
ashbsb_check( 1 === count( $ashbsb_lines ), 'only the subscription line renews' );
ashbsb_check( $ashbsb_sub_product->get_id() === $ashbsb_lines[0]->get_product_id() && 2 === $ashbsb_lines[0]->get_quantity(), 'same product and quantity' );
ashbsb_check( 39.6 === (float) $ashbsb_lines[0]->get_total(), 'agreed price × qty, got ' . $ashbsb_lines[0]->get_total() );
ashbsb_check( '2_week' === (string) $ashbsb_lines[0]->get_meta( '_ashbsb_frequency' ), 'line keeps its frequency' );
$ashbsb_ship = array_values( $ashbsb_ren->get_items( 'shipping' ) );
ashbsb_check( 1 === count( $ashbsb_ship ) && 7.0 === (float) $ashbsb_ship[0]->get_total() && 'flat_rate' === $ashbsb_ship[0]->get_method_id(), 'shipping copied' );
ashbsb_check( 46.6 === (float) $ashbsb_ren->get_total(), 'total 39.60 + 7.00, got ' . $ashbsb_ren->get_total() );
ashbsb_check( $ashbsb_user === $ashbsb_ren->get_customer_id() && '2 Queen St' === $ashbsb_ren->get_shipping_address_1() && 'rae@example.com' === $ashbsb_ren->get_billing_email(), 'customer and addresses copied' );
ashbsb_check( 'cheque' === $ashbsb_ren->get_payment_method() && 'CAD' === $ashbsb_ren->get_currency(), 'payment method and currency copied' );
ashbsb_check( (string) $ashbsb_sub->id() === (string) $ashbsb_ren->get_meta( Subscription::PARENT ), 'linked to the parent' );
ashbsb_check( '2027-02-14 10:00:00' === $ashbsb_ren->get_meta( '_ashbsb_renewal_due' ), 'due date recorded' );
ashbsb_check( null === Subscription::get( $ashbsb_ren->get_id() ) && in_array( $ashbsb_ren->get_id(), Subscription::get( $ashbsb_sub->id() )->renewal_ids(), true ), 'a renewal, listed on the parent' );
ashbsb_check( false !== strpos( implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $ashbsb_sub->id() ) ), 'content' ) ), 'Renewal order #' . $ashbsb_ren->get_id() ), 'parent note' );

// Price raised after checkout: the agreed price stays.
$ashbsb_sub_product->set_regular_price( '30' );
$ashbsb_sub_product->save();
ashbsb_check( 39.6 === (float) current( RenewalFactory::create( $ashbsb_sub, $ashbsb_due )->get_items() )->get_total(), 'agreed price kept after a price rise' );

// Free-trial parent: line total 0, renewal still at the agreed price.
$ashbsb_trial = $ashbsb_parent( 0.0 );
ashbsb_check( 39.6 === (float) current( RenewalFactory::create( $ashbsb_trial, $ashbsb_due )->get_items() )->get_total(), 'trial parent renews at the agreed price' );

// Tax is recalculated for the customer's address.
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'no' );
update_option( 'woocommerce_tax_based_on', 'shipping' );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'CA', 'tax_rate' => '13.0000', 'tax_rate_name' => 'HST', 'tax_rate_priority' => 1, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => '' ) );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );
$ashbsb_taxed = RenewalFactory::create( $ashbsb_sub, $ashbsb_due );
ashbsb_check( abs( (float) $ashbsb_taxed->get_total_tax() - 6.06 ) < 0.011, 'tax 13% of 46.60, got ' . $ashbsb_taxed->get_total_tax() );
update_option( 'woocommerce_calc_taxes', 'no' );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );

// A parent with no subscription lines can't renew.
$ashbsb_bad = Subscription::start( wc_create_order( array( 'customer_id' => $ashbsb_user ) ), Frequency::from( 'week', 2 ), 14, 'active', $ashbsb_due, 'T' );
$ashbsb_threw = false;
try {
	RenewalFactory::create( $ashbsb_bad, $ashbsb_due );
} catch ( RuntimeException $e ) {
	$ashbsb_threw = true;
}
ashbsb_check( $ashbsb_threw, 'no subscription lines: refused' );

echo "OK renewal-order\n";
