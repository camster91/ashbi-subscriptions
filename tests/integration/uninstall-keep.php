<?php
/**
 * Integration: by default ("Delete all plugin data when the plugin is deleted" off), uninstall keeps
 * every setting, scheduled action and product setting, so a reinstall carries on where it left off.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

// The setting exists and is off unless the admin turns it on.
$ashbsb_field = array_values( array_filter( Settings::fields(), static fn( $f ) => ( $f['id'] ?? '' ) === 'ashbsb_delete_data_on_uninstall' ) );
ashbsb_check( 1 === count( $ashbsb_field ), 'delete-data setting on the settings tab' );
ashbsb_check( 'checkbox' === $ashbsb_field[0]['type'] && 'no' === $ashbsb_field[0]['default'], 'delete-data setting is a checkbox, off by default' );
ashbsb_check( ! Settings::delete_data_on_uninstall(), 'off when never saved' );
delete_option( 'ashbsb_delete_data_on_uninstall' );

$ashbsb_options = array( 'ashbsb_look' => 'bold', 'ashbsb_theme' => 'dark', 'ashbsb_accent' => '#123456', 'ashbsb_retry_days' => '2,4', 'woocommerce_ashbsb_renewal_reminder_settings' => array( 'enabled' => 'yes' ) );
foreach ( $ashbsb_options as $ashbsb_opt => $ashbsb_value ) {
	update_option( $ashbsb_opt, $ashbsb_value );
}
$ashbsb_product = new WC_Product_Simple();
$ashbsb_product->set_name( 'Uninstall keep product' );
$ashbsb_product->set_regular_price( '10' );
$ashbsb_product->update_meta_data( '_ashbsb_enabled', 'yes' );
$ashbsb_product->save();
$ashbsb_next = new DateTimeImmutable( '+15 days', new DateTimeZone( 'UTC' ) );
$ashbsb_sub  = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'month', 1 ), (int) $ashbsb_next->format( 'j' ), 'active', $ashbsb_next, 'T' );
$ashbsb_id   = $ashbsb_sub->id();

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'ashbi-subscriptions/ashbi-subscriptions.php' );
}
require dirname( __DIR__, 2 ) . '/uninstall.php';
wp_cache_flush();

foreach ( $ashbsb_options as $ashbsb_opt => $ashbsb_value ) {
	ashbsb_check( get_option( $ashbsb_opt ) === $ashbsb_value, "$ashbsb_opt kept" );
}
ashbsb_check( as_has_scheduled_action( 'ashbsb_renew', array( $ashbsb_id ), 'ashbsb' ), 'renewal job kept' );
ashbsb_check( 'yes' === wc_get_product( $ashbsb_product->get_id() )->get_meta( '_ashbsb_enabled' ), 'product setting kept' );
ashbsb_check( wc_get_order( $ashbsb_id ) instanceof WC_Order, 'order kept' );

echo "OK uninstall-keep\n";
