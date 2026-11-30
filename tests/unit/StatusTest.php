<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Domain\Status;
use PHPUnit\Framework\TestCase;

final class StatusTest extends TestCase {

	public function test_moves_match_the_table(): void {
		$allowed = array(
			'trial'          => array( 'active', 'pending_cancel', 'cancelled' ),
			'active'         => array( 'paused', 'past_due', 'pending_cancel', 'cancelled', 'expired' ),
			'paused'         => array( 'active', 'pending_cancel', 'cancelled' ),
			'past_due'       => array( 'active', 'pending_cancel', 'cancelled' ),
			'pending_cancel' => array( 'active', 'trial', 'paused', 'past_due', 'cancelled' ),
			'cancelled'      => array(),
			'expired'        => array(),
		);
		self::assertSame( array_keys( $allowed ), Status::all() );
		foreach ( Status::all() as $f ) {
			foreach ( Status::all() as $t ) {
				self::assertSame( in_array( $t, $allowed[ $f ], true ), Status::can_move( $f, $t ), "$f -> $t" );
			}
		}
	}

	public function test_ended_never_restart_or_bill(): void {
		foreach ( array( 'cancelled', 'expired' ) as $e ) {
			self::assertTrue( Status::is_ended( $e ) );
			self::assertFalse( Status::is_billable( $e ) );
		}
		foreach ( array( 'trial', 'active' ) as $b ) {
			self::assertTrue( Status::is_billable( $b ) );
		}
		self::assertFalse( Status::is_billable( 'past_due' ), 'past due: no more charges until paid' );
		self::assertFalse( Status::is_billable( 'paused' ) );
		self::assertFalse( Status::is_billable( 'pending_cancel' ) );
		self::assertFalse( Status::can_move( 'active', 'nonsense' ) );
		self::assertFalse( Status::can_move( 'nonsense', 'active' ) );
		self::assertFalse( Status::is_valid( 'Active' ) );
		self::assertTrue( Status::is_valid( 'past_due' ) );
	}
}
