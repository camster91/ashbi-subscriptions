<?php
/**
 * Plain-language subscription terms.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

use Ashbi\Subscriptions\Domain\Frequency;

defined( 'ABSPATH' ) || exit;

/**
 * Builds "every 2 weeks" labels and the terms sentence shown before checkout.
 */
final class Terms {

	/**
	 * How often, in words: "every week", "every 2 weeks", "every month", "every year".
	 *
	 * @param Frequency $frequency Frequency.
	 */
	public static function label( Frequency $frequency ): string {
		$i18n = function_exists( '_n' );
		$n    = $frequency->count;

		if ( 'week' === $frequency->unit ) {
			if ( 1 === $n ) {
				return $i18n ? __( 'every week', 'ashbi-subscriptions' ) : 'every week';
			}
			/* translators: %d: number of weeks (2 or more). */
			return sprintf( $i18n ? _n( 'every %d week', 'every %d weeks', $n, 'ashbi-subscriptions' ) : 'every %d weeks', $n );
		}
		if ( 'month' === $frequency->unit ) {
			if ( 1 === $n ) {
				return $i18n ? __( 'every month', 'ashbi-subscriptions' ) : 'every month';
			}
			/* translators: %d: number of months (2 or more). */
			return sprintf( $i18n ? _n( 'every %d month', 'every %d months', $n, 'ashbi-subscriptions' ) : 'every %d months', $n );
		}
		return $i18n ? __( 'every year', 'ashbi-subscriptions' ) : 'every year';
	}

	/**
	 * The terms sentence, e.g. "$19.80 every 2 weeks until you cancel."
	 *
	 * @param string    $amount     Price per renewal as plain text, e.g. "$19.80".
	 * @param Frequency $frequency  Frequency.
	 * @param int       $trial_days Free trial days (0 for none).
	 */
	public static function sentence( string $amount, Frequency $frequency, int $trial_days, bool $plus_shipping = false ): string {
		$i18n  = function_exists( '_n' );
		$label = self::label( $frequency );
		if ( $plus_shipping ) {
			/* translators: %s: price, e.g. "$19.80". */
			$amount = sprintf( $i18n ? __( '%s plus shipping', 'ashbi-subscriptions' ) : '%s plus shipping', $amount );
		}

		if ( $trial_days > 0 ) {
			$format = $i18n
				/* translators: 1: trial length in days, 2: price, 3: how often, e.g. "every month". */
				? _n( 'Free for %1$d day, then %2$s %3$s until you cancel.', 'Free for %1$d days, then %2$s %3$s until you cancel.', $trial_days, 'ashbi-subscriptions' )
				: ( 1 === $trial_days ? 'Free for %1$d day, then %2$s %3$s until you cancel.' : 'Free for %1$d days, then %2$s %3$s until you cancel.' );
			return sprintf( $format, $trial_days, $amount, $label );
		}

		$format = $i18n
			/* translators: 1: price, 2: how often, e.g. "every 2 weeks". */
			? __( '%1$s %2$s until you cancel.', 'ashbi-subscriptions' )
			: '%1$s %2$s until you cancel.';
		return sprintf( $format, $amount, $label );
	}
}
