<?php
/**
 * Runs when the plugin is deleted. Keeps everything unless the site turned on
 * "Delete all plugin data when the plugin is deleted" (WooCommerce → Settings → Subscriptions).
 *
 * Even then, orders (subscriptions, renewals and the subscription details stored on them)
 * and customers are store data and are never touched. On multisite each site decides for itself.
 *
 * @package AshbiSubscriptions
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$ashbsb_cleanup_site = static function (): void {
	global $wpdb;

	if ( 'yes' !== get_option( 'ashbsb_delete_data_on_uninstall', 'no' ) ) {
		return;
	}

	// Settings, email settings, renewal locks and mutexes.
	foreach ( array( 'ashbsb_', '_ashbsb_lock_', '_ashbsb_mutex_', 'woocommerce_ashbsb_' ) as $ashbsb_prefix ) {
		$ashbsb_names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall.
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ashbsb_prefix ) . '%' )
		);
		foreach ( $ashbsb_names as $ashbsb_name ) {
			delete_option( $ashbsb_name );
		}
	}

	// Renewal, reminder, retry and sweep jobs.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'ashbsb' );
	}

	// Subscription settings on products (products themselves stay). Order meta is order history and stays.
	foreach ( array( '_ashbsb_enabled', '_ashbsb_frequencies', '_ashbsb_discount', '_ashbsb_trial_days' ) as $ashbsb_meta_key ) {
		delete_post_meta_by_key( $ashbsb_meta_key );
	}
};

if ( is_multisite() ) {
	// Each site's own setting decides for that site. Batches keep memory bounded on large networks.
	$ashbsb_offset = 0;
	do {
		$ashbsb_site_ids = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $ashbsb_offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		foreach ( $ashbsb_site_ids as $ashbsb_site_id ) {
			switch_to_blog( (int) $ashbsb_site_id );
			try {
				$ashbsb_cleanup_site();
			} finally {
				restore_current_blog();
			}
		}
		$ashbsb_offset += count( $ashbsb_site_ids );
	} while ( 100 === count( $ashbsb_site_ids ) );
} else {
	$ashbsb_cleanup_site();
}
