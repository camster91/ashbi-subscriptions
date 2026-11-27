<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Requirements;
use PHPUnit\Framework\TestCase;

final class RequirementsTest extends TestCase {

	public function test_missing_or_old_woocommerce_is_a_problem(): void {
		self::assertNotSame( '', Requirements::problem( null ) );
		self::assertNotSame( '', Requirements::problem( '8.9.3' ) );
		self::assertSame( '', Requirements::problem( '9.0' ) );
		self::assertSame( '', Requirements::problem( '10.4.1' ) );
	}

	public function test_ok_needs_no_translation(): void {
		self::assertFalse( Requirements::ok( null ) );
		self::assertFalse( Requirements::ok( '' ) );
		self::assertFalse( Requirements::ok( '8.9.3' ) );
		self::assertTrue( Requirements::ok( '9.0' ) );
		self::assertTrue( Requirements::ok( '10.4.1' ) );
	}

	public function test_minimum_is_nine(): void {
		self::assertSame( '9.0', Requirements::MIN_WOOCOMMERCE );
	}
}
