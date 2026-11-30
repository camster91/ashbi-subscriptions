<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Terms;
use PHPUnit\Framework\TestCase;

final class TermsTest extends TestCase {

	public function test_labels(): void {
		self::assertSame( 'every week', Terms::label( Frequency::from( 'week', 1 ) ) );
		self::assertSame( 'every 2 weeks', Terms::label( Frequency::from( 'week', 2 ) ) );
		self::assertSame( 'every 4 weeks', Terms::label( Frequency::from( 'week', 4 ) ) );
		self::assertSame( 'every month', Terms::label( Frequency::from( 'month', 1 ) ) );
		self::assertSame( 'every 3 months', Terms::label( Frequency::from( 'month', 3 ) ) );
		self::assertSame( 'every year', Terms::label( Frequency::from( 'year', 1 ) ) );
	}

	public function test_sentences(): void {
		self::assertSame( '$19.80 every 2 weeks until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'week', 2 ), 0 ) );
		self::assertSame( 'Free for 14 days, then $19.80 every month until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'month', 1 ), 14 ) );
		self::assertSame( 'Free for 1 day, then $5.00 every year until you cancel.', Terms::sentence( '$5.00', Frequency::from( 'year', 1 ), 1 ) );
	}

	public function test_plus_shipping(): void {
		self::assertSame( '$19.80 plus shipping every 2 weeks until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'week', 2 ), 0, true ) );
		self::assertSame( 'Free for 14 days, then $19.80 plus shipping every month until you cancel.', Terms::sentence( '$19.80', Frequency::from( 'month', 1 ), 14, true ) );
	}
}
