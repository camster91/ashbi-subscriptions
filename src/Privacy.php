<?php
/**
 * Adds our personal data to WooCommerce's order exporter and eraser.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

use Ashbi\Subscriptions\Account\Actions;

defined( 'ABSPATH' ) || exit;

/**
 * The only personal data we add to orders is the customer's own words: the cancel reason.
 */
final class Privacy {

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_privacy_export_order_personal_data_meta', array( self::class, 'export' ) );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( self::class, 'erase' ) );
	}

	/**
	 * Meta to export, with its label.
	 *
	 * @param array<string, string> $meta Meta keys and labels.
	 * @return array<string, string>
	 */
	public static function export( $meta ): array {
		$meta                   = is_array( $meta ) ? $meta : array();
		$meta[ Actions::REASON ] = __( 'Subscription cancel reason', 'ashbi-subscriptions' );
		return $meta;
	}

	/**
	 * Meta to erase, with its data type.
	 *
	 * @param array<string, string> $meta Meta keys and types.
	 * @return array<string, string>
	 */
	public static function erase( $meta ): array {
		$meta                   = is_array( $meta ) ? $meta : array();
		$meta[ Actions::REASON ] = 'longtext';
		return $meta;
	}
}
