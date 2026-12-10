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
	public const ACCENT  = 'ashbsb_accent';
	public const CORNERS = 'ashbsb_corners';
	public const SHADOW  = 'ashbsb_shadow';
	public const FONT    = 'ashbsb_font';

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
	 * The chosen corners: '' keeps the look's own.
	 */
	public static function corners(): string {
		return self::clean_corners( get_option( self::CORNERS, '' ) );
	}

	/**
	 * The chosen shadow: '' keeps the look's own.
	 */
	public static function shadow(): string {
		return self::clean_shadow( get_option( self::SHADOW, '' ) );
	}

	/**
	 * The chosen font: '' keeps the theme's.
	 */
	public static function font(): string {
		return self::clean_font( get_option( self::FONT, '' ) );
	}

	/**
	 * A look from the shared kit list (assets/ashbi-ui/looks.php), or minimal.
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_look( $value ): string {
		return ashbsb_kit_sanitize_look( $value, 'minimal' );
	}

	/**
	 * Corners from the shared kit list, or '' (the look's own).
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_corners( $value ): string {
		return ashbsb_kit_sanitize_corners( $value );
	}

	/**
	 * A shadow from the shared kit list, or '' (the look's own).
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_shadow( $value ): string {
		return ashbsb_kit_sanitize_shadow( $value );
	}

	/**
	 * A font from the shared kit list, or '' (the theme's).
	 *
	 * @param mixed $value Value.
	 */
	public static function clean_font( $value ): string {
		return ashbsb_kit_sanitize_font( $value );
	}

	/**
	 * Black or white, whichever reads better on the accent (WCAG contrast). Anything that is not a
	 * #rgb or #rrggbb colour gets white.
	 *
	 * @param string $hex Accent colour.
	 */
	public static function accent_ink( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#ffffff';
		}
		$lum = 0.0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$c    = $c <= 0.04045 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
			$lum += $weight * $c;
		}
		// White contrast (1.05 / (L + .05)) beats black ((L + .05) / .05) below L ≈ 0.179.
		return ( 1.05 / ( $lum + 0.05 ) ) >= ( ( $lum + 0.05 ) / 0.05 ) ? '#ffffff' : '#000000';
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
		$corners = self::corners();
		$shadow  = self::shadow();
		$font    = self::font();
		return ' data-ashbsb-look="' . esc_attr( self::look() ) . '" data-ashbsb-theme="' . esc_attr( self::theme() ) . '"'
			. ( '' !== $corners ? ' data-ashbsb-corners="' . esc_attr( $corners ) . '"' : '' )
			. ( '' !== $shadow ? ' data-ashbsb-shadow="' . esc_attr( $shadow ) . '"' : '' )
			. ( '' !== $font ? ' data-ashbsb-font="' . esc_attr( $font ) . '"' : '' );
	}

	/**
	 * Inline CSS for a non-default accent and the ink that reads on it, or ''. Set on .ashbsb-ui itself:
	 * the kit declares its defaults (and white ink) there, and a value inherited from :root would always
	 * lose to it.
	 */
	public static function inline_css(): string {
		$accent = self::accent();
		return self::DEFAULT_ACCENT === $accent ? '' : '.ashbsb-ui{--ashbsb-accent:' . $accent . ';--ashbsb-accent-ink:' . self::accent_ink( $accent ) . '}';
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
