<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Autoloader;
use PHPUnit\Framework\TestCase;

final class AutoloaderTest extends TestCase {

	public function test_autoloader_loads_only_its_namespace(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Autoloader.php';
		Autoloader::register( dirname( __DIR__, 2 ) . '/src' );
		self::assertTrue( class_exists( \Ashbi\Subscriptions\Requirements::class ) );
		self::assertFalse( class_exists( '\\Ashbi\\Subscriptions\\Nope' ) );
		self::assertFalse( class_exists( '\\Other\\Thing' ) );
	}

	public function test_autoloader_ignores_path_tricks(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Autoloader.php';
		Autoloader::register( dirname( __DIR__, 2 ) . '/src' );
		self::assertFalse( class_exists( '\\Ashbi\\Subscriptions\\..\\..\\etc\\passwd' ) );
	}
}
