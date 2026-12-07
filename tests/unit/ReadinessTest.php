<?php
declare( strict_types=1 );

namespace Ashbi\Subscriptions\Tests\Unit;

use Ashbi\Subscriptions\Admin\Readiness;
use PHPUnit\Framework\TestCase;

final class ReadinessTest extends TestCase {

	private const NOW = 1_800_000_000;

	private static function facts( array $changes = array() ): array {
		return array_merge(
			array(
				'plugin_ok'           => true,
				'stripe_present'      => true,
				'stripe_subs'         => true,
				'can_renew'           => true,
				'saved_cards_problem' => false,
				'missing_methods'     => array(),
				'sweep_scheduled'     => true,
				'oldest_overdue'      => null,
				'late_after'          => 86400,
				'now'                 => self::NOW,
				'has_products'        => true,
				'test_mode'           => true,
			),
			$changes
		);
	}

	public function test_store_wide_reason_codes(): void {
		self::assertSame( array( 'stripe_plugin', 'gateway_missing', 'saved_cards' ), Readiness::STORE_WIDE );
	}

	public function test_everything_ready(): void {
		self::assertSame(
			array(
				'stripe_plugin'  => 'ok',
				'stripe_enabled' => 'ok',
				'saved_cards'     => 'ok',
				'payment_methods' => 'ok',
				'hourly_check'    => 'ok',
				'products'       => 'ok',
				'stripe_mode'    => 'info',
			),
			Readiness::evaluate( self::facts() )
		);
	}

	public function test_stripe_plugin_missing_with_stripe_subscriptions(): void {
		$states = Readiness::evaluate( self::facts( array( 'plugin_ok' => false, 'stripe_present' => false, 'can_renew' => false ) ) );
		self::assertSame( 'problem', $states['stripe_plugin'] );
		self::assertSame( 'problem', $states['stripe_enabled'] );
		self::assertSame( 'problem', $states['saved_cards'] );
		self::assertSame( 'problem', $states['payment_methods'] );
		self::assertArrayNotHasKey( 'stripe_mode', $states, 'no mode line without the plugin' );
	}

	public function test_stripe_plugin_too_old(): void {
		$states = Readiness::evaluate( self::facts( array( 'plugin_ok' => false ) ) );
		self::assertSame( 'problem', $states['stripe_plugin'] );
		self::assertSame( 'problem', $states['saved_cards'], 'cannot know saved cards without a working plugin' );
		self::assertSame( 'info', $states['stripe_mode'] );
	}

	public function test_manual_only_store_is_not_nagged(): void {
		$states = Readiness::evaluate( self::facts( array( 'plugin_ok' => false, 'stripe_present' => false, 'stripe_subs' => false, 'can_renew' => false, 'test_mode' => null ) ) );
		self::assertSame( 'info', $states['stripe_plugin'] );
		self::assertArrayNotHasKey( 'stripe_enabled', $states );
		self::assertArrayNotHasKey( 'saved_cards', $states );
		self::assertArrayNotHasKey( 'payment_methods', $states );
		self::assertArrayNotHasKey( 'stripe_mode', $states );
		self::assertSame( 'ok', $states['hourly_check'] );
	}

	public function test_gateway_off_is_only_a_sign_up_problem(): void {
		$states = Readiness::evaluate( self::facts( array( 'can_renew' => false ) ) );
		self::assertSame( 'problem', $states['stripe_enabled'] );
		self::assertSame( 'ok', $states['stripe_plugin'] );
		self::assertSame( 'ok', $states['saved_cards'] );
	}

	public function test_saved_cards_off(): void {
		$states = Readiness::evaluate( self::facts( array( 'saved_cards_problem' => true ) ) );
		self::assertSame( 'problem', $states['saved_cards'] );
		self::assertSame( 'ok', $states['stripe_enabled'] );
	}

	public function test_hourly_check_not_scheduled(): void {
		self::assertSame( 'problem', Readiness::evaluate( self::facts( array( 'sweep_scheduled' => false ) ) )['hourly_check'] );
	}

	public function test_hourly_check_waits_as_long_as_action_scheduler_before_calling_jobs_late(): void {
		// A quiet store's background tasks only run when someone visits: a few hours late overnight is normal.
		self::assertSame( 'ok', Readiness::evaluate( self::facts( array( 'oldest_overdue' => self::NOW - 7 * 3600 ) ) )['hourly_check'] );
		self::assertSame( 'problem', Readiness::evaluate( self::facts( array( 'oldest_overdue' => self::NOW - 86401 ) ) )['hourly_check'] );
		self::assertSame( 'ok', Readiness::evaluate( self::facts( array( 'oldest_overdue' => self::NOW - 86399 ) ) )['hourly_check'] );
		self::assertSame( 'problem', Readiness::evaluate( self::facts( array( 'late_after' => 3600, 'oldest_overdue' => self::NOW - 3601 ) ) )['hourly_check'], 'uses the store\'s own past-due setting' );
	}

	public function test_hourly_check_without_a_late_after_fact_waits_a_day(): void {
		$facts = self::facts( array( 'oldest_overdue' => self::NOW - 7200 ) );
		unset( $facts['late_after'] );
		self::assertSame( 'ok', Readiness::evaluate( $facts )['hourly_check'] );
	}

	public function test_stripe_method_no_longer_available(): void {
		$states = Readiness::evaluate( self::facts( array( 'missing_methods' => array( 'stripe_sepa' ) ) ) );
		self::assertSame( 'problem', $states['payment_methods'] );
		self::assertSame( 'ok', $states['saved_cards'] );
		self::assertSame( 'ok', $states['stripe_plugin'] );
	}

	public function test_no_products_yet(): void {
		self::assertSame( 'problem', Readiness::evaluate( self::facts( array( 'has_products' => false ) ) )['products'] );
	}

	public function test_missing_facts_are_treated_as_problems_not_errors(): void {
		$states = Readiness::evaluate( array( 'now' => self::NOW ) );
		self::assertSame( 'problem', $states['hourly_check'] );
		self::assertSame( 'problem', $states['products'] );
		self::assertSame( 'info', $states['stripe_plugin'], 'no Stripe and no Stripe subscriptions: manual-only' );
	}
}
