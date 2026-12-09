<?php
/**
 * Plugin Name:       Ashbi Subscriptions
 * Plugin URI:        https://github.com/camster91/ashbi-subscriptions
 * Description:       Simple subscriptions for WooCommerce. Each subscription is a normal WooCommerce order, and each renewal is a new order.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.2
 * Requires Plugins:  woocommerce
 * Author:            Ashbi Design
 * Author URI:        https://ashbi.ca
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ashbi-subscriptions
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 *
 * @package AshbiSubscriptions
 */

defined( 'ABSPATH' ) || exit;

define( 'ASHBSB_VERSION', '1.0.0' );
define( 'ASHBSB_FILE', __FILE__ );
define( 'ASHBSB_DIR', plugin_dir_path( __FILE__ ) );
define( 'ASHBSB_URL', plugin_dir_url( __FILE__ ) );

require_once ASHBSB_DIR . 'assets/ashbi-ui/looks.php';
require_once ASHBSB_DIR . 'src/Autoloader.php';
\Ashbi\Subscriptions\Autoloader::register( ASHBSB_DIR . 'src' );

add_action(
	'plugins_loaded',
	static function (): void {
		$wc_version = defined( 'WC_VERSION' ) ? (string) WC_VERSION : null;
		if ( ! \Ashbi\Subscriptions\Requirements::ok( $wc_version ) ) {
			// Build the translated message only when the notice prints (after init).
			add_action(
				'admin_notices',
				static function () use ( $wc_version ): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( \Ashbi\Subscriptions\Requirements::problem( $wc_version ) ) );
				}
			);
			return;
		}
		\Ashbi\Subscriptions\Plugin::boot();
	}
);

// HPOS compatibility must be declared before WooCommerce initialises, even before plugins_loaded runs our boot.
register_activation_hook(
	__FILE__,
	static function (): void {
		update_option( 'ashbsb_flush_rewrite', '1', false ); // The My Account page URL needs fresh rewrite rules.
	}
);
add_action( 'before_woocommerce_init', array( \Ashbi\Subscriptions\Plugin::class, 'declare_compatibility' ) );
