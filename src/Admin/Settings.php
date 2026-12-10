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
	public const RETRY_DAYS    = 'ashbsb_retry_days';
	public const DELETE_DATA   = 'ashbsb_delete_data_on_uninstall';

	/**
	 * Wire the WooCommerce → Settings → Subscriptions tab.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( self::class, 'tab' ), 50 );
		add_action( 'woocommerce_settings_tabs_ashbsb', array( self::class, 'output' ) );
		add_action( 'woocommerce_update_options_ashbsb', array( self::class, 'save' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . self::REMINDER_DAYS, array( self::class, 'clamp_days' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . self::RETRY_DAYS, array( self::class, 'clean_retry_days' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::LOOK, array( \Ashbi\Subscriptions\Looks::class, 'clean_look' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::CORNERS, array( \Ashbi\Subscriptions\Looks::class, 'clean_corners' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::SHADOW, array( \Ashbi\Subscriptions\Looks::class, 'clean_shadow' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::FONT, array( \Ashbi\Subscriptions\Looks::class, 'clean_font' ) );
		add_action( 'woocommerce_admin_field_ashbsb_match', array( self::class, 'match_row' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::THEME, array( \Ashbi\Subscriptions\Looks::class, 'clean_theme' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . \Ashbi\Subscriptions\Looks::ACCENT, array( \Ashbi\Subscriptions\Looks::class, 'clean_accent' ) );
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
				'title'   => __( 'Failed payment retries', 'ashbi-subscriptions' ),
				'desc'    => __( 'Days after a declined card payment to try again, separated by commas (each 1–14, up to 5). Leave empty to stop at the first decline. After the last try the subscription is on hold until the customer pays.', 'ashbi-subscriptions' ),
				'id'      => self::RETRY_DAYS,
				'type'    => 'text',
				'default' => '1,3,5',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'ashbsb_options',
			),
			array(
				'title' => __( 'Storefront look', 'ashbi-subscriptions' ),
				'type'  => 'title',
				'desc'  => __( 'How the subscribe box on product pages and the Subscriptions page in My Account look.', 'ashbi-subscriptions' ),
				'id'    => 'ashbsb_looks',
			),
			array(
				'title'   => __( 'Look', 'ashbi-subscriptions' ),
				'id'      => \Ashbi\Subscriptions\Looks::LOOK,
				'type'    => 'select',
				'default' => 'minimal',
				'options' => array_map(
					static function ( array $look ): string {
						return $look['label'];
					},
					ashbsb_kit_looks()
				),
			),
			array( 'type' => 'ashbsb_match' ),
			array(
				'title'   => __( 'Corners', 'ashbi-subscriptions' ),
				'desc'    => __( 'Look default keeps the corners that come with the look.', 'ashbi-subscriptions' ),
				'desc_tip' => true,
				'id'      => \Ashbi\Subscriptions\Looks::CORNERS,
				'type'    => 'select',
				'default' => '',
				'options' => ashbsb_kit_corners(),
			),
			array(
				'title'    => __( 'Shadow', 'ashbi-subscriptions' ),
				'desc'     => __( 'Look default keeps the shadow that comes with the look.', 'ashbi-subscriptions' ),
				'desc_tip' => true,
				'id'       => \Ashbi\Subscriptions\Looks::SHADOW,
				'type'     => 'select',
				'default'  => '',
				'options'  => ashbsb_kit_shadows(),
			),
			array(
				'title'    => __( 'Font', 'ashbi-subscriptions' ),
				'desc'     => __( 'Fonts already on the visitor’s device, so nothing is downloaded.', 'ashbi-subscriptions' ),
				'desc_tip' => true,
				'id'       => \Ashbi\Subscriptions\Looks::FONT,
				'type'     => 'select',
				'default'  => '',
				'options'  => ashbsb_kit_fonts(),
			),
			array(
				'title'   => __( 'Theme', 'ashbi-subscriptions' ),
				'desc'    => __( 'Dark uses light text and no background of its own, so only pick it if your store’s background is dark.', 'ashbi-subscriptions' ),
				'desc_tip' => true,
				'id'      => \Ashbi\Subscriptions\Looks::THEME,
				'type'    => 'select',
				'default' => 'light',
				'options' => array(
					'light' => __( 'Light', 'ashbi-subscriptions' ),
					'dark'  => __( 'Dark (for stores with a dark background)', 'ashbi-subscriptions' ),
					'auto'  => __( 'Match the visitor’s device (for stores that switch to a dark background)', 'ashbi-subscriptions' ),
				),
			),
			array(
				'title'   => __( 'Accent colour', 'ashbi-subscriptions' ),
				'id'      => \Ashbi\Subscriptions\Looks::ACCENT,
				'type'    => 'color',
				'default' => \Ashbi\Subscriptions\Looks::DEFAULT_ACCENT,
				'css'     => 'width:7em;',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'ashbsb_looks',
			),
			array(
				'title' => __( 'Plugin data', 'ashbi-subscriptions' ),
				'type'  => 'title',
				'desc'  => __( 'Deleting the plugin keeps its settings, scheduled renewals and product subscription settings, so reinstalling carries on where it left off. Orders and customers are never deleted.', 'ashbi-subscriptions' ),
				'id'    => 'ashbsb_data',
			),
			array(
				'title'   => __( 'Delete data', 'ashbi-subscriptions' ),
				'desc'    => __( 'Delete all plugin data when the plugin is deleted', 'ashbi-subscriptions' ),
				'desc_tip' => __( 'Removes this plugin\'s settings, scheduled renewals and reminders, and the subscription settings on products. Orders (including subscription and renewal orders) and customers are kept.', 'ashbi-subscriptions' ),
				'id'      => self::DELETE_DATA,
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'ashbsb_data',
			),
		);
	}

	/**
	 * Print the fields.
	 */
	public static function output(): void {
		echo Readiness::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
		\WC_Admin_Settings::output_fields( self::fields() );
		self::enqueue_match();
	}

	/**
	 * Print the "Match my site" button row.
	 */
	public static function match_row(): void {
		echo '<tr><th scope="row" class="titledesc"></th><td class="forminp"><button type="button" class="button" id="ashbsb-match">' . esc_html__( 'Match my site', 'ashbi-subscriptions' ) . '</button> <span id="ashbsb-match-note" role="status"></span></td></tr>';
	}

	/**
	 * Load the button's script with what the theme gave, by field. With nothing found, a click changes nothing.
	 */
	private static function enqueue_match(): void {
		$match  = ashbsb_kit_site_match();
		$ids    = array(
			'accent'  => \Ashbi\Subscriptions\Looks::ACCENT,
			'corners' => \Ashbi\Subscriptions\Looks::CORNERS,
			'theme'   => \Ashbi\Subscriptions\Looks::THEME,
		);
		$values = array();
		foreach ( $ids as $key => $id ) {
			if ( isset( $match[ $key ] ) ) {
				$values[ $id ] = $match[ $key ];
			}
		}
		if ( $values ) {
			$values[ \Ashbi\Subscriptions\Looks::FONT ] = $match['font'];
		}
		$data = array(
			'values' => (object) $values,
			'notice' => ashbsb_kit_site_match_notice( $match, array_keys( $ids ) ),
		);
		wp_enqueue_script( 'ashbsb-match-site', ASHBSB_URL . 'assets/js/match-site.js', array(), ASHBSB_VERSION, true );
		wp_add_inline_script( 'ashbsb-match-site', 'window.ashbsbMatch = ' . wp_json_encode( $data ) . ';', 'before' );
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
	 * Whether deleting the plugin should also delete its data. Off unless the admin turned it on.
	 */
	public static function delete_data_on_uninstall(): bool {
		return 'yes' === get_option( self::DELETE_DATA, 'no' );
	}

	/**
	 * Days before a renewal to email a reminder, 0 for none. Default 3.
	 */
	public static function reminder_days(): int {
		$raw = get_option( self::REMINDER_DAYS, '3' );
		return is_numeric( $raw ) ? max( 0, min( 14, (int) $raw ) ) : 3;
	}

	/**
	 * Days after the first decline to retry: each 1–14, ascending, no repeats, at most 5. Default 1, 3, 5.
	 *
	 * @return int[]
	 */
	public static function retry_days(): array {
		return self::parse_retry_days( (string) get_option( self::RETRY_DAYS, '1,3,5' ) );
	}

	/**
	 * Clean the saved retry days.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function clean_retry_days( $value ): string {
		return implode( ',', self::parse_retry_days( is_string( $value ) ? $value : '' ) );
	}

	/**
	 * Parse a comma-separated list of retry days.
	 *
	 * @param string $raw Raw value.
	 * @return int[]
	 */
	private static function parse_retry_days( string $raw ): array {
		$days = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && ctype_digit( $part ) && (int) $part > 0 ) {
				$days[] = min( 14, (int) $part );
			}
		}
		$days = array_values( array_unique( $days ) );
		sort( $days );
		return array_slice( $days, 0, 5 );
	}
}
