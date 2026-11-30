<?php
/**
 * Store settings for subscriptions.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads settings, always clamped to safe values.
 */
final class Settings {

	public const REMINDER_DAYS = 'ashbsb_reminder_days';

	/**
	 * Days before a renewal to email a reminder, 0 for none. Default 3.
	 */
	public static function reminder_days(): int {
		$raw = get_option( self::REMINDER_DAYS, '3' );
		return is_numeric( $raw ) ? max( 0, min( 14, (int) $raw ) ) : 3;
	}
}
