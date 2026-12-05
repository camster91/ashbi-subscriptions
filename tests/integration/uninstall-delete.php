<?php
/**
 * Integration: with "Delete all plugin data when the plugin is deleted" on, uninstall removes the
 * plugin's options, scheduled actions and product settings, but never orders or customers.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_options = array( 'ashbsb_look', 'ashbsb_theme', 'ashbsb_accent', 'ashbsb_retry_days', 'woocommerce_ashbsb_renewal_reminder_settings' );
foreach ( $ashbsb_options as $ashbsb_opt ) {
	update_option( $ashbsb_opt, 'x' );
}
update_option( 'ashbsb_delete_data_on_uninstall', 'yes' );

// A subscription product, a customer and a subscription with its renewal job.
$ashbsb_product = new WC_Product_Simple();
$ashbsb_product->set_name( 'Uninstall delete product' );
$ashbsb_product->set_regular_price( '10' );
$ashbsb_product->update_meta_data( '_ashbsb_enabled', 'yes' );
$ashbsb_product->update_meta_data( '_ashbsb_frequencies', 'month:1' );
$ashbsb_product->save();
$ashbsb_user = get_user_by( 'login', 'ashbsb_uninstall_delete' );
$ashbsb_user = $ashbsb_user ? (int) $ashbsb_user->ID : wp_create_user( 'ashbsb_uninstall_delete', wp_generate_password(), 'uninstall-delete@example.com' );
ashbsb_check( is_int( $ashbsb_user ) && $ashbsb_user > 0, 'customer created' );
$ashbsb_next = new DateTimeImmutable( '+12 days', new DateTimeZone( 'UTC' ) );
$ashbsb_sub  = Subscription::start( wc_create_order( array( 'customer_id' => $ashbsb_user ) ), Frequency::from( 'month', 1 ), (int) $ashbsb_next->format( 'j' ), 'active', $ashbsb_next, 'T' );
$ashbsb_id   = $ashbsb_sub->id();
ashbsb_check( as_has_scheduled_action( 'ashbsb_renew', array( $ashbsb_id ), 'ashbsb' ), 'renewal job scheduled before uninstall' );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'ashbi-subscriptions/ashbi-subscriptions.php' );
}
require dirname( __DIR__, 2 ) . '/uninstall.php';
wp_cache_flush();

foreach ( array_merge( $ashbsb_options, array( 'ashbsb_delete_data_on_uninstall' ) ) as $ashbsb_opt ) {
	ashbsb_check( false === get_option( $ashbsb_opt ), "$ashbsb_opt removed" );
}
ashbsb_check( ! as_has_scheduled_action( null, null, 'ashbsb' ), 'scheduled actions removed' );
$ashbsb_product = wc_get_product( $ashbsb_product->get_id() );
ashbsb_check( $ashbsb_product instanceof WC_Product, 'product kept' );
ashbsb_check( '' === $ashbsb_product->get_meta( '_ashbsb_enabled' ) && '' === $ashbsb_product->get_meta( '_ashbsb_frequencies' ), 'subscription product settings removed' );

// Store data stays: the order, its subscription details and the customer.
$ashbsb_order = wc_get_order( $ashbsb_id );
ashbsb_check( $ashbsb_order instanceof WC_Order, 'order kept' );
ashbsb_check( 'active' === $ashbsb_order->get_meta( Subscription::STATUS ), 'subscription details on the order kept' );
ashbsb_check( false !== get_user_by( 'id', $ashbsb_user ), 'customer kept' );

echo "OK uninstall-delete\n";
