<?php
/**
 * Integration: uninstall removes the plugin's options, including the look settings.
 *
 * @package AshbiSubscriptions
 */

require __DIR__ . '/helpers.php';

foreach ( array( 'ashbsb_look', 'ashbsb_theme', 'ashbsb_accent', 'ashbsb_retry_days', 'woocommerce_ashbsb_renewal_reminder_settings' ) as $ashbsb_opt ) {
	update_option( $ashbsb_opt, 'x' );
}
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'ashbi-subscriptions/ashbi-subscriptions.php' );
}
require dirname( __DIR__, 2 ) . '/uninstall.php';
wp_cache_flush();
foreach ( array( 'ashbsb_look', 'ashbsb_theme', 'ashbsb_accent', 'ashbsb_retry_days', 'woocommerce_ashbsb_renewal_reminder_settings' ) as $ashbsb_opt ) {
	ashbsb_check( false === get_option( $ashbsb_opt ), "$ashbsb_opt removed" );
}
echo "OK uninstall-options\n";
