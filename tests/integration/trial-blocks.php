<?php
/**
 * Integration: what the readme promises for free trials, reminders and block checkout —
 * a $0 free-trial cart still asks Stripe to save the card (classic and block checkout), the reminder for a
 * paused subscription names the day billing restarts, and the plugin declares block checkout compatibility.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

// Every check runs and each failure is printed, so one run shows every finding that fails.
$GLOBALS['ashbsb_failed'] = array();
$ashbsb_soft = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		$GLOBALS['ashbsb_failed'][] = $message;
		echo 'FAILED: ' . $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
	}
};

// Block checkout compatibility is declared.
$ashbsb_blocks = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( 'cart_checkout_blocks' );
$ashbsb_soft( in_array( 'ashbi-subscriptions/ashbi-subscriptions.php', $ashbsb_blocks['compatible'] ?? array(), true ), 'block checkout compatibility declared' );

// A virtual product with a free trial: the cart total is $0.
wp_set_current_user( 1 );
// User 1 had free trials in earlier scripts; one trial per customer is tested in review-d-one-trial.php.
add_filter( 'ashbsb_allow_repeat_trial', '__return_true' );
wc_load_cart();
$ashbsb_cart = WC()->cart;
$ashbsb_p    = new WC_Product_Simple();
$ashbsb_p->set_name( 'Trial app' );
$ashbsb_p->set_regular_price( '15' );
$ashbsb_p->set_virtual( true );
AdminFields::save_from( $ashbsb_p, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ), 'ashbsb_trial_days' => '14' ) );
$ashbsb_trial = $ashbsb_p->save();
$ashbsb_plain = new WC_Product_Simple();
$ashbsb_plain->set_name( 'Free sticker' );
$ashbsb_plain->set_regular_price( '0' );
$ashbsb_plain->set_virtual( true );
$ashbsb_plain = $ashbsb_plain->save();

$ashbsb_fill = static function ( int $product, bool $subscribe ) use ( $ashbsb_cart ): void {
	$ashbsb_cart->empty_cart();
	wc_clear_notices();
	$ashbsb_cart->add_to_cart( $product, 1, 0, array(), $subscribe ? array( 'ashbsb_frequency' => '1_month' ) : array() );
	$ashbsb_cart->calculate_totals();
};
$ashbsb_order = static function ( string $method ) use ( $ashbsb_trial ): WC_Order {
	$o    = wc_create_order( array( 'customer_id' => 1 ) );
	$line = $o->get_item( $o->add_product( wc_get_product( $ashbsb_trial ), 1, array( 'subtotal' => 0, 'total' => 0 ) ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->save();
	$o->set_payment_method( $method );
	$o->calculate_totals();
	$o->save();
	return wc_get_order( $o->get_id() );
};

// Without an automatic (Stripe) gateway nothing changes: a $0 cart needs no payment.
$ashbsb_fill( $ashbsb_trial, true );
$ashbsb_soft( 0.0 === (float) $ashbsb_cart->get_total( 'edit' ), 'free-trial cart total is 0' );
$ashbsb_soft( false === $ashbsb_cart->needs_payment(), 'no Stripe: a $0 trial cart needs no payment (unchanged)' );
$ashbsb_soft( false === $ashbsb_order( 'cheque' )->needs_payment(), 'no Stripe: a $0 trial order needs no payment (unchanged)' );

// With Stripe available, the trial cart goes through Stripe so the card is saved (SetupIntent) for renewals.
ashbsb_use_test_stripe();
$ashbsb_fill( $ashbsb_trial, true );
$ashbsb_soft( true === $ashbsb_cart->needs_payment(), 'Stripe available: a $0 trial cart needs payment, so the card is saved' );
$ashbsb_soft( true === $ashbsb_order( 'stripe_ashbsbtest' )->needs_payment(), 'Stripe available: a $0 trial order paid by Stripe needs payment (block checkout and order-pay)' );
$ashbsb_soft( false === $ashbsb_order( 'cheque' )->needs_payment(), 'a $0 trial order paid another way is unchanged' );
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
$ashbsb_get = rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
$ashbsb_soft( true === ( $ashbsb_get->get_data()['needs_payment'] ?? null ), 'block checkout (Store API cart) asks for payment for a $0 trial, got ' . wp_json_encode( $ashbsb_get->get_data()['needs_payment'] ?? null ) );

// A $0 cart without a subscription is left alone.
$ashbsb_fill( $ashbsb_plain, false );
$ashbsb_soft( false === $ashbsb_cart->needs_payment(), 'a $0 cart without a subscription is unchanged' );
$ashbsb_cart->empty_cart();
wp_set_current_user( 0 );

// The reminder for a paused subscription names the day billing restarts (the pause end), not the old date.
update_option( Settings::REMINDER_DAYS, 3 );
$GLOBALS['ashbsb_mail'] = array();
add_filter(
	'pre_wp_mail',
	static function ( $r, $atts ) {
		$GLOBALS['ashbsb_mail'][] = $atts;
		return true;
	},
	10,
	2
);
$ashbsb_utc   = new DateTimeZone( 'UTC' );
$ashbsb_until = new DateTimeImmutable( '+3 days +5 minutes', $ashbsb_utc ); // Inside the reminder window.
$ashbsb_old   = $ashbsb_until->modify( '-2 weeks' ); // Paused for 2 weekly periods from this date.
$ashbsb_o     = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_o->set_billing_email( 'paused@example.com' );
$ashbsb_o->save();
$ashbsb_sub = Subscription::start( $ashbsb_o, Frequency::from( 'week', 1 ), (int) $ashbsb_old->format( 'j' ), 'active', $ashbsb_old, '$5.00 every week until you cancel' );
$ashbsb_sub->set_pause_until( $ashbsb_until );
$ashbsb_soft( Subscription::get_fresh( $ashbsb_sub->id() )->move_to( 'paused' ), 'paused for 2 periods' );
$GLOBALS['ashbsb_mail'] = array();
Runner::remind_job( $ashbsb_sub->id() );
$ashbsb_sent = array_values( array_filter( $GLOBALS['ashbsb_mail'], static fn( $m ) => false !== stripos( (string) $m['subject'], 'renew' ) ) );
$ashbsb_soft( 1 === count( $ashbsb_sent ), 'one reminder for the paused subscription, got ' . count( $ashbsb_sent ) );
$ashbsb_fmt = (string) get_option( 'date_format' );
$ashbsb_soft( false !== strpos( (string) $ashbsb_sent[0]['message'], wp_date( $ashbsb_fmt, $ashbsb_until->getTimestamp() ) ), 'reminder names the pause-end date ' . wp_date( $ashbsb_fmt, $ashbsb_until->getTimestamp() ) );
$ashbsb_soft( false === strpos( (string) $ashbsb_sent[0]['message'], wp_date( $ashbsb_fmt, $ashbsb_old->getTimestamp() ) ), 'reminder does not quote the past date ' . wp_date( $ashbsb_fmt, $ashbsb_old->getTimestamp() ) );

ashbsb_check( array() === $GLOBALS['ashbsb_failed'], count( $GLOBALS['ashbsb_failed'] ) . ' check(s) failed: ' . implode( ' | ', $GLOBALS['ashbsb_failed'] ) );
echo "OK trial-blocks\n";
