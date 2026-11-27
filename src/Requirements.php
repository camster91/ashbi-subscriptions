<?php
/**
 * Checks that WooCommerce is present and new enough.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

defined( 'ABSPATH' ) || exit;

/**
 * Requirements guard.
 */
final class Requirements {

	public const MIN_WOOCOMMERCE = '9.0';

	/**
	 * Whether the active WooCommerce is good enough. No translation, so it is safe before init.
	 *
	 * @param string|null $wc_version Active WooCommerce version, or null when it is not active.
	 */
	public static function ok( ?string $wc_version ): bool {
		return null !== $wc_version && '' !== $wc_version && version_compare( $wc_version, self::MIN_WOOCOMMERCE, '>=' );
	}

	/**
	 * Describe what is wrong, or return '' when everything is fine. Translates, so call it at init or later.
	 *
	 * @param string|null $wc_version Active WooCommerce version, or null when it is not active.
	 */
	public static function problem( ?string $wc_version ): string {
		$i18n = function_exists( '__' );
		if ( null === $wc_version || '' === $wc_version ) {
			return $i18n
				? __( 'Ashbi Subscriptions needs WooCommerce. Install and activate WooCommerce to use it.', 'ashbi-subscriptions' )
				: 'Ashbi Subscriptions needs WooCommerce. Install and activate WooCommerce to use it.';
		}
		if ( version_compare( $wc_version, self::MIN_WOOCOMMERCE, '<' ) ) {
			$format = $i18n
				/* translators: 1: required WooCommerce version, 2: installed version. */
				? __( 'Ashbi Subscriptions needs WooCommerce %1$s or newer. You have %2$s.', 'ashbi-subscriptions' )
				: 'Ashbi Subscriptions needs WooCommerce %1$s or newer. You have %2$s.';
			return sprintf( $format, self::MIN_WOOCOMMERCE, $wc_version );
		}
		return '';
	}
}
