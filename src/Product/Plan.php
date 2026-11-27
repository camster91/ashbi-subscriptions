<?php
/**
 * A product's subscribe-and-save settings.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Product;

use Ashbi\Subscriptions\Domain\Frequency;

defined( 'ABSPATH' ) || exit;

/**
 * Cleaned plan values for one product. Build with sanitize() output.
 */
final class Plan {

	public const ENABLED     = '_ashbsb_enabled';
	public const FREQUENCIES = '_ashbsb_frequencies';
	public const DISCOUNT    = '_ashbsb_discount';
	public const TRIAL_DAYS  = '_ashbsb_trial_days';

	public const MAX_DISCOUNT = 90;
	public const MAX_TRIAL    = 90;

	/**
	 * Cleaned values.
	 *
	 * @var array{enabled:bool,frequencies:string[],discount:float,trial_days:int}
	 */
	private array $clean;

	/**
	 * Build from sanitize() output.
	 *
	 * @param array $clean Output of sanitize().
	 */
	public function __construct( array $clean ) {
		$this->clean = self::sanitize( $clean );
	}

	/**
	 * Clean raw settings from a form or meta.
	 *
	 * @param array $raw Keys enabled, frequencies (array or comma string), discount, trial_days.
	 * @return array{enabled:bool,frequencies:string[],discount:float,trial_days:int}
	 */
	public static function sanitize( array $raw ): array {
		$enabled = $raw['enabled'] ?? false;
		$enabled = true === $enabled || 'yes' === $enabled || '1' === $enabled || 1 === $enabled;

		$wanted = $raw['frequencies'] ?? array();
		if ( is_string( $wanted ) ) {
			$wanted = explode( ',', $wanted );
		}
		$wanted = array_map( static fn( $k ): string => trim( (string) $k ), is_array( $wanted ) ? $wanted : array() );

		$frequencies = array();
		foreach ( Frequency::ALLOWED as $unit => $counts ) {
			foreach ( $counts as $count ) {
				$key = $count . '_' . $unit;
				if ( in_array( $key, $wanted, true ) ) {
					$frequencies[] = $key;
				}
			}
		}

		$discount = is_numeric( $raw['discount'] ?? null ) ? (float) $raw['discount'] : 0.0;
		$discount = round( min( self::MAX_DISCOUNT, max( 0.0, $discount ) ), 2 );

		$trial = is_numeric( $raw['trial_days'] ?? null ) ? (int) $raw['trial_days'] : 0;
		$trial = min( self::MAX_TRIAL, max( 0, $trial ) );

		return array(
			'enabled'     => $enabled,
			'frequencies' => $frequencies,
			'discount'    => (float) $discount,
			'trial_days'  => $trial,
		);
	}

	/**
	 * Offered frequencies, shortest first.
	 *
	 * @return Frequency[]
	 */
	public function frequencies(): array {
		return array_map( array( Frequency::class, 'from_key' ), $this->clean['frequencies'] );
	}

	/**
	 * Whether the product offers a frequency key.
	 *
	 * @param string $key Frequency key such as "2_week".
	 */
	public function offers( string $key ): bool {
		return in_array( $key, $this->clean['frequencies'], true );
	}

	/** Subscribe-and-save discount, in percent. */
	public function discount(): float {
		return $this->clean['discount'];
	}

	/** Free trial length in days (0 for none). */
	public function trial_days(): int {
		return $this->clean['trial_days'];
	}

	/**
	 * Subscribe price for a base price.
	 *
	 * @param float $base     Regular (or sale) price.
	 * @param int   $decimals Store price decimals.
	 */
	public function price( float $base, int $decimals = 2 ): float {
		return max( 0.0, round( $base * ( 1 - $this->clean['discount'] / 100 ), $decimals ) );
	}
}
