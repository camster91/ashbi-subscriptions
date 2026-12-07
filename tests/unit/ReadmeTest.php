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

	public function test_faq_explains_what_refunds_do_to_a_subscription(): void {
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		self::assertSame( 1, preg_match( '/^== Frequently Asked Questions ==\s*$(.*?)(?=^== )/ms', $readme, $faq ), 'FAQ section present' );
		self::assertSame( 1, preg_match( '/^= [^=\n]*refund[^=\n]*=\s*$(.*?)(?=^= |\z)/msi', $faq[1], $answer ), 'an FAQ question about refunds' );
		self::assertMatchesRegularExpression( '/full refund of the first order[^.]*cancel/i', $answer[1], 'says a full refund of the first order cancels the subscription' );
		self::assertMatchesRegularExpression( '/partial refund/i', $answer[1], 'says what a partial refund does' );
		self::assertMatchesRegularExpression( '/renewal order/i', $answer[1], 'says what refunding a renewal order does' );
	}

	public function test_faq_explains_renewal_price_and_shipping(): void {
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		self::assertSame( 1, preg_match( '/^== Frequently Asked Questions ==\s*$(.*?)(?=^== )/ms', $readme, $faq ), 'FAQ section present' );
		self::assertSame( 1, preg_match( '/^= [^=\n]*renewal[^=\n]*price[^=\n]*=\s*$(.*?)(?=^= |\z)/msi', $faq[1], $answer ), 'an FAQ question about the renewal price' );
		self::assertMatchesRegularExpression( '/price[^.]*sign-up/i', $answer[1], 'says renewals charge the price at sign-up' );
		self::assertMatchesRegularExpression( '/sale price/i', $answer[1], 'says a sale price at sign-up carries on' );
		self::assertMatchesRegularExpression( '/discount/i', $answer[1], 'mentions the subscribe discount' );
		self::assertMatchesRegularExpression( '/subscribe again/i', $answer[1], 'says how a customer gets a new price' );
		self::assertMatchesRegularExpression( '/shipping[^.]*first order/i', $answer[1], 'says renewal shipping repeats the first order\'s shipping' );
	}

	public function test_faq_explains_how_to_check_renewals_will_charge(): void {
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
		self::assertSame( 1, preg_match( '/^== Frequently Asked Questions ==\s*$(.*?)(?=^== )/ms', $readme, $faq ), 'FAQ section present' );
		self::assertSame( 1, preg_match( '/^= [^=\n]*(sure|check)[^=\n]*renew[^=\n]*=\s*$(.*?)(?=^= |\z)/msi', $faq[1], $answer ), 'an FAQ question about checking renewals will work' );
		self::assertMatchesRegularExpression( '/Ready to renew/', $answer[2], 'names the Ready to renew checklist' );
		self::assertMatchesRegularExpression( '/Settings[^.]*Subscriptions/', $answer[2], 'says where it is' );
		self::assertMatchesRegularExpression( '/invoice/i', $answer[2], 'says what happens when a check fails' );
		self::assertMatchesRegularExpression( '/Payment/', $answer[2], 'mentions the Payment line in the Subscription box' );
	}
}
