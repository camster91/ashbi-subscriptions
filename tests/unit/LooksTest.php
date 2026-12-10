<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Looks;
use PHPUnit\Framework\TestCase;

final class LooksTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ashbsb_test_options'] = array();
	}

	public function test_looks_come_from_the_kit_and_unknown_looks_fall_back_to_minimal(): void {
		self::assertTrue( function_exists( 'ashbsb_kit_looks' ), 'the kit list is loaded' );
		self::assertSame( 'aura', Looks::clean_look( 'aura' ) );
		self::assertSame( 'glow', Looks::clean_look( 'glow' ) );
		self::assertSame( 'brutal', Looks::clean_look( 'brutal' ) );
		self::assertSame( 'minimal', Looks::clean_look( 'swiss' ) );
		self::assertSame( 'minimal', Looks::clean_look( array( 'bold' ) ) );
	}

	public function test_corners_are_one_of_the_kit_options_or_empty(): void {
		self::assertSame( 'ashbsb_corners', Looks::CORNERS );
		self::assertSame( 'round', Looks::clean_corners( 'round' ) );
		self::assertSame( 'sharp', Looks::clean_corners( 'sharp' ) );
		self::assertSame( '', Looks::clean_corners( 'swiss' ) );
		self::assertSame( '', Looks::clean_corners( null ) );
		$GLOBALS['ashbsb_test_options'][ Looks::CORNERS ] = 'soft';
		self::assertSame( 'soft', Looks::corners() );
	}

	public function test_accent_ink_is_black_on_light_accents_and_white_otherwise(): void {
		self::assertSame( '#ffffff', Looks::accent_ink( '#2457ff' ) );
		self::assertSame( '#000000', Looks::accent_ink( '#ffd400' ) );
		self::assertSame( '#ffffff', Looks::accent_ink( 'zz' ) );
	}

	public function test_attributes_print_corners_only_when_set(): void {
		self::assertStringNotContainsString( 'corners', Looks::attributes() );
		$GLOBALS['ashbsb_test_options'][ Looks::CORNERS ] = 'round';
		self::assertStringContainsString( ' data-ashbsb-corners="round"', Looks::attributes() );
		$GLOBALS['ashbsb_test_options'][ Looks::CORNERS ] = '"><script>';
		self::assertStringNotContainsString( 'corners', Looks::attributes() );
	}

	public function test_shadow_and_font_print_only_when_set_to_a_kit_option(): void {
		$plain = ' data-ashbsb-look="minimal" data-ashbsb-theme="light"';
		self::assertSame( $plain, Looks::attributes(), 'unset adds nothing' );
		$GLOBALS['ashbsb_test_options'] = array( Looks::SHADOW => 'hard', Looks::FONT => 'mono' );
		self::assertSame( $plain . ' data-ashbsb-shadow="hard" data-ashbsb-font="mono"', Looks::attributes() );
		foreach ( array( 'huge', array( 'hard' ), 'look', 'theme', '"><script>' ) as $bad ) {
			$GLOBALS['ashbsb_test_options'] = array( Looks::SHADOW => $bad, Looks::FONT => $bad );
			self::assertSame( $plain, Looks::attributes() );
			self::assertSame( '', Looks::clean_shadow( $bad ) );
			self::assertSame( '', Looks::clean_font( $bad ) );
		}
	}

	public function test_inline_css_prints_the_accent_ink(): void {
		self::assertSame( '', Looks::inline_css(), 'the default accent adds nothing (the kit already sets white ink)' );
		$GLOBALS['ashbsb_test_options'][ Looks::ACCENT ] = '#1a7f37';
		self::assertStringContainsString( '--ashbsb-accent-ink:#ffffff', Looks::inline_css() );
		$GLOBALS['ashbsb_test_options'][ Looks::ACCENT ] = '#ffd400';
		self::assertStringContainsString( '--ashbsb-accent:#ffd400', Looks::inline_css() );
		self::assertStringContainsString( '--ashbsb-accent-ink:#000000', Looks::inline_css() );
	}

	public function test_the_package_check_requires_the_kit_list(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/scripts/check-package.sh' );
		self::assertStringContainsString( 'assets/ashbi-ui/looks.php', $script );
		self::assertStringContainsString( 'assets/js/match-site.js', $script );
		$plugin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/ashbi-subscriptions.php' );
		self::assertStringContainsString( "assets/ashbi-ui/looks.php'", $plugin );
	}

	public function test_no_hard_coded_look_list_remains_in_src(): void {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src' ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$src = (string) file_get_contents( $file->getPathname() );
			self::assertDoesNotMatchRegularExpression( "/'editorial'\\s*(=>|,)/", $src, $file->getFilename() . ' lists the looks itself' );
		}
	}

	public function test_settings_offer_every_kit_look_and_a_corners_select(): void {
		$fields = \Ashbi\Subscriptions\Admin\Settings::fields();
		$by_id  = array_column( $fields, null, 'id' );
		self::assertSame( array_keys( ashbsb_kit_looks() ), array_keys( $by_id[ Looks::LOOK ]['options'] ) );
		self::assertArrayHasKey( Looks::CORNERS, $by_id );
		self::assertSame( 'select', $by_id[ Looks::CORNERS ]['type'] );
		self::assertSame( array( '', 'sharp', 'soft', 'round' ), array_keys( $by_id[ Looks::CORNERS ]['options'] ) );
		self::assertSame( '', $by_id[ Looks::CORNERS ]['default'] );
		self::assertSame( ashbsb_kit_shadows(), $by_id[ Looks::SHADOW ]['options'] );
		self::assertSame( ashbsb_kit_fonts(), $by_id[ Looks::FONT ]['options'] );
		self::assertSame( array( '', '' ), array( $by_id[ Looks::SHADOW ]['default'], $by_id[ Looks::FONT ]['default'] ) );
	}
}
