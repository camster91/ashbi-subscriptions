<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Domain\Frequency;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FrequencyTest extends TestCase {

	private function d( string $s ): DateTimeImmutable {
		return new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) );
	}

	public function test_weeks(): void {
		self::assertEquals( $this->d( '2027-01-15 09:30:00' ), Frequency::from( 'week', 2 )->next( $this->d( '2027-01-01 09:30:00' ), 1 ) );
		self::assertEquals( $this->d( '2027-01-29 09:30:00' ), Frequency::from( 'week', 4 )->next( $this->d( '2027-01-01 09:30:00' ), 1 ) );
	}

	public function test_month_end_does_not_drift(): void {
		$m   = Frequency::from( 'month', 1 );
		$feb = $m->next( $this->d( '2027-01-31 10:00:00' ), 31 );
		self::assertEquals( $this->d( '2027-02-28 10:00:00' ), $feb );
		self::assertEquals( $this->d( '2027-03-31 10:00:00' ), $m->next( $feb, 31 ) );
		self::assertEquals( $this->d( '2028-02-29 10:00:00' ), $m->next( $this->d( '2028-01-31 10:00:00' ), 31 ) );
	}

	public function test_three_months_and_year(): void {
		self::assertEquals( $this->d( '2027-02-28 00:00:00' ), Frequency::from( 'month', 3 )->next( $this->d( '2026-11-30 00:00:00' ), 30 ) );
		self::assertEquals( $this->d( '2029-02-28 00:00:00' ), Frequency::from( 'year', 1 )->next( $this->d( '2028-02-29 00:00:00' ), 29 ) );
	}

	public function test_non_utc_input_is_converted(): void {
		$t    = new DateTimeImmutable( '2027-01-31 20:00:00', new DateTimeZone( 'America/Toronto' ) ); // Feb 1 01:00 UTC.
		$next = Frequency::from( 'month', 1 )->next( $t, 1 );
		self::assertEquals( $this->d( '2027-03-01 01:00:00' ), $next );
		self::assertSame( 'UTC', $next->getTimezone()->getName() );
	}

	public function test_months_follow_the_store_time_zone(): void {
		$tz = new DateTimeZone( 'America/Toronto' );
		// 28 Feb 21:00 in Toronto is 1 March in UTC; billed on the 31st of each month, store time.
		$from = new DateTimeImmutable( '2027-02-28 21:00:00', $tz );
		$next = Frequency::from( 'month', 1 )->next( $from, 31, $tz );
		self::assertSame( '2027-03-31 21:00', $next->setTimezone( $tz )->format( 'Y-m-d H:i' ) );
		self::assertSame( 'UTC', $next->getTimezone()->getName() );
		// Weeks keep the store's time of day across a daylight-saving change.
		$week = Frequency::from( 'week', 1 )->next( new DateTimeImmutable( '2027-03-10 09:00:00', $tz ), 10, $tz );
		self::assertSame( '2027-03-17 09:00', $week->setTimezone( $tz )->format( 'Y-m-d H:i' ) );
	}

	public function test_rejects_unsupported(): void {
		foreach ( array( array( 'day', 1 ), array( 'week', 5 ), array( 'month', 0 ), array( 'year', 2 ), array( 'WEEK', 1 ), array( 'month', -1 ) ) as $b ) {
			try {
				Frequency::from( $b[0], $b[1] );
				self::fail( 'accepted ' . implode( ' ', $b ) );
			} catch ( InvalidArgumentException $e ) {
				self::assertTrue( true );
			}
		}
		self::assertSame( '2_week', Frequency::from( 'week', 2 )->key() );
		self::assertSame( '3_month', Frequency::from_key( '3_month' )->key() );
		$this->expectException( InvalidArgumentException::class );
		Frequency::from_key( '2_week; x' );
	}

	public function test_rejects_bad_anchor_day(): void {
		$this->expectException( InvalidArgumentException::class );
		Frequency::from( 'month', 1 )->next( $this->d( '2027-01-01 00:00:00' ), 32 );
	}
}
