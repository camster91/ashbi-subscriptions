<?php
/**
 * How often a subscription bills, and the date maths for the next bill.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * A billing frequency such as "every 2 weeks". Immutable.
 */
final class Frequency {

	public const ALLOWED = array(
		'week'  => array( 1, 2, 3, 4 ),
		'month' => array( 1, 2, 3 ),
		'year'  => array( 1 ),
	);

	/**
	 * Build from a unit and count.
	 *
	 * @param string $unit  One of week, month, year (lower case).
	 * @param int    $count How many units between bills.
	 */
	private function __construct( public readonly string $unit, public readonly int $count ) {}

	/**
	 * Create a frequency, rejecting anything outside ALLOWED.
	 *
	 * @param string $unit  Unit.
	 * @param int    $count Count.
	 * @throws InvalidArgumentException When not allowed.
	 */
	public static function from( string $unit, int $count ): self {
		if ( ! isset( self::ALLOWED[ $unit ] ) || ! in_array( $count, self::ALLOWED[ $unit ], true ) ) {
			throw new InvalidArgumentException( 'Unsupported billing frequency.' );
		}
		return new self( $unit, $count );
	}

	/**
	 * Create from a stored key such as "2_week".
	 *
	 * @param string $key Key.
	 * @throws InvalidArgumentException When malformed or not allowed.
	 */
	public static function from_key( string $key ): self {
		if ( ! preg_match( '/^([1-9])_(week|month|year)$/', $key, $m ) ) {
			throw new InvalidArgumentException( 'Unsupported billing frequency.' );
		}
		return self::from( $m[2], (int) $m[1] );
	}

	/**
	 * Stored key, e.g. "2_week".
	 */
	public function key(): string {
		return $this->count . '_' . $this->unit;
	}

	/**
	 * The next billing time after $from, in UTC, keeping the store's time of day.
	 *
	 * The maths runs in the store's time zone, so "the 31st" and "a week later" mean what the store owner and
	 * customer see. Months and years land on $anchor_day, or the last day of a shorter month, so a subscription
	 * started on the 31st bills on the 31st whenever it can.
	 *
	 * @param DateTimeImmutable $from       Current billing time (any time zone).
	 * @param int               $anchor_day Day of month (store time) the subscription bills on (1-31).
	 * @param DateTimeZone|null $zone       Time zone to count in; defaults to the store's (UTC outside WordPress).
	 * @throws InvalidArgumentException When $anchor_day is outside 1-31.
	 */
	public function next( DateTimeImmutable $from, int $anchor_day, ?DateTimeZone $zone = null ): DateTimeImmutable {
		if ( $anchor_day < 1 || $anchor_day > 31 ) {
			throw new InvalidArgumentException( 'Anchor day must be 1-31.' );
		}
		$utc  = new DateTimeZone( 'UTC' );
		$from = $from->setTimezone( $zone ?? self::store_zone() );

		if ( 'week' === $this->unit ) {
			return $from->modify( '+' . ( 7 * $this->count ) . ' days' )->setTimezone( $utc );
		}

		$months = 'year' === $this->unit ? 12 * $this->count : $this->count;
		$index  = (int) $from->format( 'Y' ) * 12 + (int) $from->format( 'n' ) - 1 + $months;
		$year   = intdiv( $index, 12 );
		$month  = $index % 12 + 1;
		$last   = (int) $from->setDate( $year, $month, 1 )->format( 't' );

		return $from->setDate( $year, $month, min( $anchor_day, $last ) )->setTimezone( $utc );
	}

	/**
	 * The store's time zone, or UTC outside WordPress.
	 */
	public static function store_zone(): DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}
}
