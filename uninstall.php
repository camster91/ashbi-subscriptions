<?php
/**
 * Removes plugin settings and locks. Orders, subscriptions and renewals are store data and are never touched.
 *
 * @package AshbiSubscriptions
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'ashbsb_', '_ashbsb_lock_', '_ashbsb_mutex_', 'woocommerce_ashbsb_' ) as $ashbsb_prefix ) {
	$ashbsb_names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall.
		$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ashbsb_prefix ) . '%' )
	);
	foreach ( $ashbsb_names as $ashbsb_name ) {
		delete_option( $ashbsb_name );
	}
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'ashbsb' );
}
