<?php
/**
 * Storefront looks: the Ashbi UI kit look, light/dark theme and accent colour.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

defined( 'ABSPATH' ) || exit;

/**
 * Every value is cleaned on read, so a hand-edited option can never reach the page raw.
 */
final class Looks {

	public const LOOK   = 'ashbsb_look';
	public const THEME  = 'ashbsb_theme';
	public const ACCENT = 'ashbsb_accent';

	public const LOOKS          = array( 'minimal', 'editorial', 'bold', 'glass' );
	public const THEMES         = array( 'light', 'dark', 'auto' );
	public const DEFAULT_ACCENT = '#2457ff';

	/**
	 * The chosen look.
	 */
	public static function look(): string {
		return self::clean_look( get_option( self::LOOK, 'minimal' ) );
	}

	/**
	 * The chosen theme.
	 */
	public static function theme(): string {
		return self::clean_theme( get_option( self::THEME, 'light' ) );
	}

	/**
	 * The chosen accent colour, as #rrggbb.
	 */
	public static function accent(): string {
		return self::clean_accent( get_option( self::ACCENT, self::DEFAULT_ACCENT ) );
	}

	/**
	 * A look name, or minimal.
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_look( $value ): string {
		return is_string( $value ) && in_array( $value, self::LOOKS, true ) ? $value : 'minimal';
	}

	/**
	 * A theme name, or light.
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_theme( $value ): string {
		return is_string( $value ) && in_array( $value, self::THEMES, true ) ? $value : 'light';
	}

	/**
	 * A #rrggbb colour (short #rgb expanded), or the default.
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_accent( $value ): string {
		$raw = is_string( $value ) ? trim( $value ) : '';
		if ( '' !== $raw && '#' !== $raw[0] ) {
			$raw = '#' . $raw; // Typed without the "#".
		}
		$hex = '' !== $raw ? sanitize_hex_color( $raw ) : null;
		if ( ! is_string( $hex ) || '' === $hex ) {
			return self::DEFAULT_ACCENT;
		}
		$hex = strtolower( $hex );
		if ( 4 === strlen( $hex ) ) {
			$hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
		}
		return $hex;
	}

	/**
	 * The kit's data attributes, with a leading space, escaped.
	 */
	public static function attributes(): string {
		return ' data-ashbsb-look="' . esc_attr( self::look() ) . '" data-ashbsb-theme="' . esc_attr( self::theme() ) . '"';
	}

	/**
	 * Inline CSS for a non-default accent, or ''. Set on .ashbsb-ui itself: the kit declares its default
	 * there, and a value inherited from :root would always lose to it.
	 */
	public static function inline_css(): string {
		$accent = self::accent();
		return self::DEFAULT_ACCENT === $accent ? '' : '.ashbsb-ui{--ashbsb-accent:' . $accent . '}';
	}

	/**
	 * Load the kit styles (and the accent) on the current page.
	 */
	public static function enqueue(): void {
		wp_enqueue_style( 'ashbsb-ui', ASHBSB_URL . 'assets/ashbi-ui/front.css', array(), ASHBSB_VERSION );
		$css = self::inline_css();
		if ( '' !== $css ) {
			wp_add_inline_style( 'ashbsb-ui', $css );
		}
	}
}
