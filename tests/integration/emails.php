<?php
/**
 * Integration: renewal reminder, cancelled and paused emails, and the settings screen.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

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
$ashbsb_take = static function (): array {
	$m                      = $GLOBALS['ashbsb_mail'];
	$GLOBALS['ashbsb_mail'] = array();
	return $m;
};
$ashbsb_utc = new DateTimeZone( 'UTC' );
// Reminders go out only close to the real date, so the next payment is 3 days (plus a little) away.
$ashbsb_next = new DateTimeImmutable( '+3 days +5 minutes', $ashbsb_utc );
$ashbsb_date = wp_date( (string) get_option( 'date_format' ), $ashbsb_next->getTimestamp() );
$ashbsb_new  = static function ( string $status = 'active' ) use ( $ashbsb_next ): Subscription {
	$o = wc_create_order( array( 'customer_id' => 1 ) );
	$o->set_billing_email( 'mailtest@example.com' );
	$o->set_billing_first_name( 'Mo' );
	$o->save();
	return Subscription::start( $o, Frequency::from( 'week', 2 ), (int) $ashbsb_next->format( 'j' ), $status, $ashbsb_next, '$19.80 every 2 weeks until you cancel <b>!</b>' );
};

// Registered and on by default.
$ashbsb_emails = WC()->mailer()->get_emails();
foreach ( array( 'ashbsb_renewal_reminder', 'ashbsb_cancelled', 'ashbsb_paused' ) as $ashbsb_key ) {
	$ashbsb_found = null;
	foreach ( $ashbsb_emails as $ashbsb_email ) {
		if ( $ashbsb_key === $ashbsb_email->id ) {
			$ashbsb_found = $ashbsb_email;
		}
	}
	ashbsb_check( null !== $ashbsb_found && $ashbsb_found->is_enabled() && $ashbsb_found->is_customer_email(), "$ashbsb_key registered, enabled, to the customer" );
}

// Reminder for a billable subscription: one email with the date and escaped terms.
$ashbsb_take();
$ashbsb_sub = $ashbsb_new();
$ashbsb_take();
Runner::remind_job( $ashbsb_sub->id() );
$ashbsb_sent = $ashbsb_take();
ashbsb_check( 1 === count( $ashbsb_sent ), 'one reminder, got ' . count( $ashbsb_sent ) );
ashbsb_check( 'mailtest@example.com' === ( is_array( $ashbsb_sent[0]['to'] ) ? $ashbsb_sent[0]['to'][0] : $ashbsb_sent[0]['to'] ), 'to the billing email' );
$ashbsb_body = (string) $ashbsb_sent[0]['message'];
ashbsb_check( false !== strpos( $ashbsb_body, $ashbsb_date ), 'reminder names the date' );
ashbsb_check( false !== strpos( $ashbsb_body, '$19.80 every 2 weeks until you cancel &lt;b&gt;!&lt;/b&gt;' ), 'reminder shows the escaped terms' );

// No reminder for a cancelled subscription.
$ashbsb_gone = $ashbsb_new();
$ashbsb_gone->move_to( 'cancelled' );
$ashbsb_take();
Runner::remind_job( $ashbsb_gone->id() );
ashbsb_check( array() === array_filter( $ashbsb_take(), static fn( $m ) => false !== stripos( (string) $m['subject'], 'renew' ) ), 'no reminder once cancelled' );

// Cancel: cancelled email. Cancel at period end: email with the end date.
$ashbsb_c = $ashbsb_new();
$ashbsb_take();
$ashbsb_c->move_to( 'cancelled' );
$ashbsb_m = $ashbsb_take();
ashbsb_check( 1 === count( $ashbsb_m ) && false !== stripos( (string) $ashbsb_m[0]['subject'], 'cancelled' ), 'cancelled email' );
$ashbsb_pc = $ashbsb_new();
$ashbsb_take();
$ashbsb_pc->move_to( 'pending_cancel' );
$ashbsb_m = $ashbsb_take();
ashbsb_check( 1 === count( $ashbsb_m ) && false !== strpos( (string) $ashbsb_m[0]['message'], $ashbsb_date ), 'period-end cancel email names the end date' );
Subscription::get( $ashbsb_pc->id() )->move_to( 'cancelled' );
ashbsb_check( array() === $ashbsb_take(), 'no second email when the period ends' );

// Pause: paused email.
$ashbsb_p = $ashbsb_new();
$ashbsb_take();
$ashbsb_p->move_to( 'paused' );
$ashbsb_m = $ashbsb_take();
ashbsb_check( 1 === count( $ashbsb_m ) && false !== stripos( (string) $ashbsb_m[0]['subject'], 'paused' ), 'paused email' );

// Settings: clamped, and 0 turns reminders off.
WC_Admin_Settings::save_fields( Settings::fields(), array( Settings::REMINDER_DAYS => '99' ) );
ashbsb_check( 14 === Settings::reminder_days(), 'saved value clamped to 14, got ' . get_option( Settings::REMINDER_DAYS ) );
WC_Admin_Settings::save_fields( Settings::fields(), array( Settings::REMINDER_DAYS => '-4' ) );
ashbsb_check( 0 === Settings::reminder_days(), 'negative clamped to 0' );
WC_Admin_Settings::save_fields( Settings::fields(), array( Settings::REMINDER_DAYS => '3' ) );
// save_fields() saved every other field on the page as blank; put them back to their defaults.
foreach ( array( Settings::RETRY_DAYS, \Ashbi\Subscriptions\Looks::LOOK, \Ashbi\Subscriptions\Looks::THEME, \Ashbi\Subscriptions\Looks::ACCENT ) as $ashbsb_opt ) {
	delete_option( $ashbsb_opt );
}
ashbsb_check( isset( apply_filters( 'woocommerce_settings_tabs_array', array() )['ashbsb'] ), 'settings tab added' );

echo "OK emails\n";
