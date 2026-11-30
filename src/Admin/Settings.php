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
	 * Wire the WooCommerce → Settings → Subscriptions tab.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( self::class, 'tab' ), 50 );
		add_action( 'woocommerce_settings_tabs_ashbsb', array( self::class, 'output' ) );
		add_action( 'woocommerce_update_options_ashbsb', array( self::class, 'save' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . self::REMINDER_DAYS, array( self::class, 'clamp_days' ) );
	}

	/**
	 * Add the tab.
	 *
	 * @param array $tabs Tabs.
	 */
	public static function tab( $tabs ): array {
		$tabs          = (array) $tabs;
		$tabs['ashbsb'] = __( 'Subscriptions', 'ashbi-subscriptions' );
		return $tabs;
	}

	/**
	 * The fields, in WooCommerce settings format.
	 */
	public static function fields(): array {
		return array(
			array(
				'title' => __( 'Subscriptions', 'ashbi-subscriptions' ),
				'type'  => 'title',
				'desc'  => __( 'Renewal emails. Each email can be turned off or edited under WooCommerce → Settings → Emails.', 'ashbi-subscriptions' ),
				'id'    => 'ashbsb_options',
			),
			array(
				'title'             => __( 'Renewal reminder', 'ashbi-subscriptions' ),
				'desc'              => __( 'Days before each renewal to email the customer a reminder. 0 turns reminders off.', 'ashbi-subscriptions' ),
				'id'                => self::REMINDER_DAYS,
				'type'              => 'number',
				'default'           => '3',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '14',
					'step' => '1',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'ashbsb_options',
			),
		);
	}

	/**
	 * Print the fields.
	 */
	public static function output(): void {
		\WC_Admin_Settings::output_fields( self::fields() );
	}

	/**
	 * Save the fields (WooCommerce checks the settings nonce and capability before this runs).
	 */
	public static function save(): void {
		\WC_Admin_Settings::save_fields( self::fields() );
	}

	/**
	 * Keep reminder days between 0 and 14.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function clamp_days( $value ): string {
		return (string) ( is_numeric( $value ) ? max( 0, min( 14, (int) $value ) ) : 3 );
	}

	/**
	 * Days before a renewal to email a reminder, 0 for none. Default 3.
	 */
	public static function reminder_days(): int {
		$raw = get_option( self::REMINDER_DAYS, '3' );
		return is_numeric( $raw ) ? max( 0, min( 14, (int) $raw ) ) : 3;
	}
}
