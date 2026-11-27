<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Product\Plan;
use PHPUnit\Framework\TestCase;

final class PlanTest extends TestCase {

	public function test_sanitize_cleans_everything(): void {
		$c = Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '1_month,9_week,2_week,1_month,1_month; x', 'discount' => '150', 'trial_days' => '-3' ) );
		self::assertSame( array( 'enabled' => true, 'frequencies' => array( '2_week', '1_month' ), 'discount' => 90.0, 'trial_days' => 0 ), $c );
		self::assertSame( array( 'enabled' => false, 'frequencies' => array(), 'discount' => 0.0, 'trial_days' => 0 ), Plan::sanitize( array() ) );
		self::assertSame( 12.35, Plan::sanitize( array( 'discount' => '12.345' ) )['discount'] );
		self::assertSame( 90, Plan::sanitize( array( 'trial_days' => '400' ) )['trial_days'] );
		self::assertSame( array( '1_week', '1_year' ), Plan::sanitize( array( 'frequencies' => array( '1_year', '1_week' ) ) )['frequencies'] );
		self::assertSame( 0.0, Plan::sanitize( array( 'discount' => 'abc' ) )['discount'] );
		self::assertFalse( Plan::sanitize( array( 'enabled' => 'no' ) )['enabled'] );
	}

	public function test_price_and_offers(): void {
		$p = new Plan( Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '2_week', 'discount' => '10' ) ) );
		self::assertSame( 19.8, $p->price( 22.0 ) );
		self::assertSame( 0.0, $p->price( 0.0 ) );
		self::assertSame( 19.0, $p->price( 21.11, 0 ) );
		self::assertTrue( $p->offers( '2_week' ) );
		self::assertFalse( $p->offers( '1_month' ) );
		self::assertSame( '2_week', $p->frequencies()[0]->key() );
		self::assertSame( 10.0, $p->discount() );
		self::assertSame( 0, $p->trial_days() );
	}
}
