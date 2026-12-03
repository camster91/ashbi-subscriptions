<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ReadmeTest extends TestCase {

	public function test_readme_has_an_upgrade_notice_for_the_stable_version(): void {
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		self::assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)/m', $readme, $stable ), 'Stable tag present' );
		self::assertSame( 1, preg_match( '/^== Upgrade Notice ==\s*$(.*?)(?=^== |\z)/ms', $readme, $section ), 'Upgrade Notice section present' );
		self::assertSame( 1, preg_match( '/^= ' . preg_quote( $stable[1], '/' ) . ' =\s*\n\s*\S.{0,299}$/m', $section[1] ), 'a short notice for ' . $stable[1] );
	}
}
