<?php
/**
 * Integration: review fixes for the renewal engine — tax-inclusive prices, orphan orders, stuck dates,
 * catching up missed periods, shipping, busy locks, timed pauses, email previews, cancel clean-up.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Admin\OrderBox;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Renewal\RenewalFactory;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Renewal\Schedule;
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
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_at   = static fn( string $rel ): DateTimeImmutable => new DateTimeImmutable( $rel, $ashbsb_utc );
$ashbsb_user = wp_insert_user( array( 'user_login' => 'fix' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'fix' . wp_rand() . '@example.com', 'role' => 'customer' ) );
$ashbsb_virt = new WC_Product_Simple();
$ashbsb_virt->set_name( 'Virtual sub' );
$ashbsb_virt->set_regular_price( '22' );
$ashbsb_virt->set_virtual( true );
$ashbsb_virt->save();
$ashbsb_new = static function ( string $status, DateTimeImmutable $next, string $freq = '2_week' ) use ( $ashbsb_user, $ashbsb_virt ): Subscription {
	$o = wc_create_order( array( 'customer_id' => $ashbsb_user ) );
	$o->set_billing_email( 'fix@example.com' );
	$o->set_payment_method( 'cheque' );
	$line = $o->get_item( $o->add_product( $ashbsb_virt, 1, array( 'subtotal' => 19.8, 'total' => 19.8 ) ) );
	$line->update_meta_data( '_ashbsb_frequency', $freq );
	$line->update_meta_data( '_ashbsb_unit_price', '19.8' );
	$line->save();
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from_key( $freq ), (int) $next->format( 'j' ), $status, $next, 'T' );
};
$ashbsb_count = static fn( Subscription $s ): int => count( Subscription::get_fresh( $s->id() )->renewal_ids() );
$ashbsb_notes = static fn( int $id ): string => implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );

// 1. Prices entered including tax: the renewal charges what the first order charged.
$ashbsb_cust = wp_insert_user( array( 'user_login' => 'incl' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'incl' . wp_rand() . '@example.com', 'role' => 'customer' ) );
wp_set_current_user( $ashbsb_cust );
wc_load_cart();
WC()->customer = new WC_Customer( $ashbsb_cust, true );
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Cash' ) );
WC()->payment_gateways()->init();
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'yes' );
update_option( 'woocommerce_tax_based_on', 'base' );
update_option( 'woocommerce_default_country', 'CA:ON' );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'CA', 'tax_rate' => '13.0000', 'tax_rate_name' => 'HST', 'tax_rate_priority' => 1, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => '' ) );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );
WC()->customer->set_billing_country( 'CA' );
WC()->customer->set_billing_state( 'ON' );
$ashbsb_incl = new WC_Product_Simple();
$ashbsb_incl->set_name( 'Incl' );
$ashbsb_incl->set_regular_price( '22' );
$ashbsb_incl->set_virtual( true );
AdminFields::save_from( $ashbsb_incl, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week' ), 'ashbsb_discount' => '10' ) );
$ashbsb_incl->save();
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $ashbsb_incl->get_id(), 1, 0, array(), array( 'ashbsb_frequency' => '2_week' ) );
WC()->cart->calculate_totals();
$ashbsb_pid = WC()->checkout()->create_order( array( 'payment_method' => 'cod', 'billing_email' => 'incl@example.com', 'billing_first_name' => 'I', 'billing_last_name' => 'N', 'billing_country' => 'CA', 'billing_state' => 'ON' ) );
wc_get_order( $ashbsb_pid )->update_status( 'processing' );
$ashbsb_isub = Subscription::get_fresh( $ashbsb_pid );
$ashbsb_iren = RenewalFactory::create( $ashbsb_isub, $ashbsb_isub->next_payment() );
ashbsb_check( abs( (float) wc_get_order( $ashbsb_pid )->get_total() - (float) $ashbsb_iren->get_total() ) < 0.011, 'tax-inclusive store: renewal ' . $ashbsb_iren->get_total() . ' equals first order ' . wc_get_order( $ashbsb_pid )->get_total() );
update_option( 'woocommerce_calc_taxes', 'no' );
update_option( 'woocommerce_prices_include_tax', 'no' );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );
WC()->cart->empty_cart();
wp_set_current_user( 0 );

// 2. A failure after the order exists leaves one order for the date, not two.
$ashbsb_o2 = $ashbsb_new( 'active', $ashbsb_at( '-1 hour' ) );
$GLOBALS['ashbsb_boom'] = true;
$ashbsb_boom            = static function ( $d ) {
	if ( $GLOBALS['ashbsb_boom'] && false !== strpos( (string) $d['comment_content'], 'Renewal order #' ) ) {
		throw new RuntimeException( 'db hiccup' );
	}
	return $d;
};
add_filter( 'woocommerce_new_order_note_data', $ashbsb_boom );
Runner::run( $ashbsb_o2->id() );
$GLOBALS['ashbsb_boom'] = false;
remove_filter( 'woocommerce_new_order_note_data', $ashbsb_boom );
Runner::run( $ashbsb_o2->id() );
$ashbsb_ids = Subscription::get_fresh( $ashbsb_o2->id() )->renewal_ids();
$ashbsb_live = array_filter( $ashbsb_ids, static fn( $id ) => wc_get_order( $id ) && 'trash' !== wc_get_order( $id )->get_status() );
ashbsb_check( 1 === count( $ashbsb_live ), 'one renewal order for the date after a failure, got ' . count( $ashbsb_live ) );

// 3. A renewal already exists for the due date: the date moves on (no stuck subscription), and the box refuses such a date.
$ashbsb_due3 = $ashbsb_at( '-1 hour' );
$ashbsb_s3   = $ashbsb_new( 'active', $ashbsb_due3 );
$ashbsb_r3 = Runner::run( $ashbsb_s3->id() );
wc_get_order( $ashbsb_r3->get_id() )->update_status( 'processing' ); // Paid, so only the stuck date is in play.
Subscription::get_fresh( $ashbsb_s3->id() )->set_next_payment( $ashbsb_due3 ); // As if the date had been set back onto a billed date.
Runner::run( $ashbsb_s3->id() );
$ashbsb_f3 = Subscription::get_fresh( $ashbsb_s3->id() );
ashbsb_check( 1 === $ashbsb_count( $ashbsb_s3 ) && $ashbsb_f3->next_payment() > $ashbsb_at( 'now' ), 'stuck date repaired without a second order' );
$ashbsb_probs = OrderBox::apply( $ashbsb_f3, '', wp_date( 'Y-m-d', $ashbsb_due3->getTimestamp() ) );
ashbsb_check( array() !== $ashbsb_probs && Subscription::get_fresh( $ashbsb_s3->id() )->next_payment() > $ashbsb_at( 'now' ), 'box refuses a date that was already billed' );

// 4. Missed periods: one renewal, then the schedule skips ahead to the future (anchor kept), with a note.
$ashbsb_s4 = $ashbsb_new( 'active', $ashbsb_at( '-43 days' ) );
$GLOBALS['ashbsb_mail'] = array();
for ( $ashbsb_i = 0; $ashbsb_i < 5; $ashbsb_i++ ) {
	Runner::run( $ashbsb_s4->id() );
}
$ashbsb_f4 = Subscription::get_fresh( $ashbsb_s4->id() );
ashbsb_check( 1 === $ashbsb_count( $ashbsb_s4 ), 'catching up makes one renewal, got ' . $ashbsb_count( $ashbsb_s4 ) );
ashbsb_check( $ashbsb_f4->next_payment() > $ashbsb_at( 'now' ) && $ashbsb_f4->next_payment() <= $ashbsb_at( '+14 days' ), 'next date is the first future one' );
ashbsb_check( false !== strpos( $ashbsb_notes( $ashbsb_s4->id() ), 'skipped' ), 'skipped dates noted' );

// 5. Shipping is copied only when something renewed ships.
$ashbsb_s5  = $ashbsb_new( 'active', $ashbsb_at( '+1 day' ) );
$ashbsb_o5  = wc_get_order( $ashbsb_s5->id() );
$ashbsb_mug = new WC_Product_Simple();
$ashbsb_mug->set_name( 'Mug' );
$ashbsb_mug->set_regular_price( '12' );
$ashbsb_mug->save();
$ashbsb_o5->add_product( $ashbsb_mug, 1 );
$ashbsb_sh = new WC_Order_Item_Shipping();
$ashbsb_sh->set_props( array( 'method_title' => 'Flat rate', 'method_id' => 'flat_rate', 'total' => '9' ) );
$ashbsb_o5->add_item( $ashbsb_sh );
$ashbsb_o5->calculate_totals();
$ashbsb_o5->save();
$ashbsb_r5 = RenewalFactory::create( Subscription::get_fresh( $ashbsb_s5->id() ), $ashbsb_at( '+1 day' ) );
ashbsb_check( 0.0 === (float) $ashbsb_r5->get_shipping_total() && 19.8 === (float) $ashbsb_r5->get_total(), 'virtual renewal charges no shipping, got ' . $ashbsb_r5->get_total() );

// 6. A busy status lock doesn't leave a pause or a period-end cancel unfinished; the sweep covers them too.
foreach ( array( 'paused', 'pending_cancel' ) as $ashbsb_st ) {
	$ashbsb_s6 = $ashbsb_new( 'active', $ashbsb_at( '-1 hour' ) );
	$ashbsb_s6->move_to( $ashbsb_st );
	if ( 'paused' === $ashbsb_st ) {
		Subscription::get_fresh( $ashbsb_s6->id() )->set_pause_until( $ashbsb_at( '-10 minutes' ) );
	}
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Mutex::name( 'sub-' . $ashbsb_s6->id() ), time() . ':other' ) ); // phpcs:ignore WordPress.DB
	as_unschedule_all_actions( 'ashbsb_renew', array( $ashbsb_s6->id() ), 'ashbsb' ); // The job has been claimed.
	Runner::run( $ashbsb_s6->id() );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Mutex::name( 'sub-' . $ashbsb_s6->id() ) ) ); // phpcs:ignore WordPress.DB
	ashbsb_check( null !== Schedule::next_job( $ashbsb_s6->id() ), "$ashbsb_st: retried later when the lock was busy" );
	as_unschedule_all_actions( 'ashbsb_renew', array( $ashbsb_s6->id() ), 'ashbsb' );
	Runner::sweep();
	$ashbsb_want = 'paused' === $ashbsb_st ? array( 'active' ) : array( 'cancelled' );
	ashbsb_check( in_array( Subscription::get_fresh( $ashbsb_s6->id() )->status(), $ashbsb_want, true ), "$ashbsb_st: the sweep finishes it, got " . Subscription::get_fresh( $ashbsb_s6->id() )->status() );
}

// 7. A pause that ends before the paid period ends keeps the original date; a reminder comes before a timed restart.
$ashbsb_s7 = $ashbsb_new( 'active', $ashbsb_at( '+13 days' ) );
$ashbsb_s7->move_to( 'paused' );
Subscription::get_fresh( $ashbsb_s7->id() )->set_pause_until( $ashbsb_at( '+5 days' ) );
$ashbsb_r7 = Runner::run( $ashbsb_s7->id(), $ashbsb_at( '+5 days +1 minute' ) );
$ashbsb_f7 = Subscription::get_fresh( $ashbsb_s7->id() );
ashbsb_check( null === $ashbsb_r7 && 'active' === $ashbsb_f7->status() && $ashbsb_at( '+13 days' )->format( 'Y-m-d' ) === $ashbsb_f7->next_payment()->format( 'Y-m-d' ), 'short pause: no early charge, original date kept' );
$ashbsb_s7b = $ashbsb_new( 'active', $ashbsb_at( '+2 days' ) );
$ashbsb_s7b->move_to( 'paused' );
Subscription::get_fresh( $ashbsb_s7b->id() )->set_pause_until( $ashbsb_at( '+30 days' ) );
$ashbsb_rem = Schedule::next_job( $ashbsb_s7b->id(), 'ashbsb_remind' );
ashbsb_check( null !== $ashbsb_rem && abs( $ashbsb_rem - ( $ashbsb_at( '+30 days' )->getTimestamp() - 3 * DAY_IN_SECONDS ) ) < 5, 'reminder before a timed restart' );

// 8. WooCommerce's email preview works for every subscription email.
foreach ( array( 'Ashbi\Subscriptions\Emails\RenewalReminder', 'Ashbi\Subscriptions\Emails\Cancelled', 'Ashbi\Subscriptions\Emails\Paused' ) as $ashbsb_cls ) {
	$ashbsb_ok = true;
	try {
		$ashbsb_prev = wc_get_container()->get( \Automattic\WooCommerce\Internal\Admin\EmailPreview\EmailPreview::class );
		$ashbsb_prev->set_email_type( $ashbsb_cls );
		$ashbsb_ok = '' !== (string) $ashbsb_prev->render();
	} catch ( Throwable $e ) {
		$ashbsb_ok = false;
	}
	ashbsb_check( $ashbsb_ok, "preview renders: $ashbsb_cls" );
}

// 9 and 15. Cancelling cancels unpaid renewal orders and clears the next date.
$ashbsb_s9 = $ashbsb_new( 'active', $ashbsb_at( '-1 hour' ) );
$ashbsb_r9 = Runner::run( $ashbsb_s9->id() );
Subscription::get_fresh( $ashbsb_s9->id() )->move_to( 'cancelled' );
ashbsb_check( 'cancelled' === wc_get_order( $ashbsb_r9->get_id() )->get_status(), 'unpaid renewal cancelled with the subscription' );
ashbsb_check( null === Subscription::get_fresh( $ashbsb_s9->id() )->next_payment(), 'cancel clears the next date' );

// 12. Reminders: none when turned off after queueing, none when the date has moved since.
$ashbsb_s12 = $ashbsb_new( 'active', $ashbsb_at( '+3 days +5 minutes' ) );
update_option( 'ashbsb_reminder_days', 0 );
$GLOBALS['ashbsb_mail'] = array();
Runner::remind_job( $ashbsb_s12->id() );
ashbsb_check( array() === $GLOBALS['ashbsb_mail'], 'no reminder once reminders are off' );
update_option( 'ashbsb_reminder_days', 3 );
Subscription::get_fresh( $ashbsb_s12->id() )->set_next_payment( $ashbsb_at( '+20 days' ) );
$GLOBALS['ashbsb_mail'] = array();
Runner::remind_job( $ashbsb_s12->id() );
ashbsb_check( array() === $GLOBALS['ashbsb_mail'], 'no reminder for a date that moved later' );

// 14. Resuming with a past date never schedules a job at that past date.
$GLOBALS['ashbsb_past_job'] = false;
$ashbsb_spy = static function ( $id ) {
	$at = Schedule::next_job( (int) $id );
	if ( null !== $at && $at < time() - 60 ) {
		$GLOBALS['ashbsb_past_job'] = true;
	}
};
$ashbsb_s14 = $ashbsb_new( 'active', $ashbsb_at( '+5 days' ) );
OrderBox::apply( $ashbsb_s14, 'pause', '' );
Subscription::get_fresh( $ashbsb_s14->id() )->set_next_payment( $ashbsb_at( '-2 days' ) );
add_action( Subscription::CHANGED, $ashbsb_spy, 20 );
OrderBox::apply( Subscription::get_fresh( $ashbsb_s14->id() ), 'resume', '' );
remove_action( Subscription::CHANGED, $ashbsb_spy, 20 );
ashbsb_check( ! $GLOBALS['ashbsb_past_job'], 'resume never queues the stale past date' );

echo "OK renewal-fixes\n";
