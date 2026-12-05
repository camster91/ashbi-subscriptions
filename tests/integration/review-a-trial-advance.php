<?php
/**
 * Integration (review I6): when a free trial ends, the next payment date moves on before the status changes.
 * Otherwise the "trial → active" change queues a renewal job at the old (past) date, and a runner that picks it
 * up at once sees the brand-new renewal as unpaid.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Trial advance' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();

$ashbsb_o = wc_create_order( array( 'customer_id' => 1 ) );
$ashbsb_o->set_billing_email( 'trial-advance@example.com' );
$ashbsb_o->set_payment_method( 'cheque' );
$ashbsb_line = $ashbsb_o->get_item( $ashbsb_o->add_product( $ashbsb_prod, 1, array( 'subtotal' => 0, 'total' => 0 ) ) );
$ashbsb_line->update_meta_data( '_ashbsb_frequency', '1_month' );
$ashbsb_line->update_meta_data( '_ashbsb_unit_price', '10' );
$ashbsb_line->save();
$ashbsb_o->calculate_totals();
$ashbsb_o->save();
$ashbsb_end = new DateTimeImmutable( '-1 hour', $ashbsb_utc );
$ashbsb_sub = Subscription::start( $ashbsb_o, Frequency::from( 'month', 1 ), (int) $ashbsb_end->format( 'j' ), 'trial', $ashbsb_end, 'T', $ashbsb_end );
$ashbsb_id  = $ashbsb_sub->id();

// What the next payment date is at the moment the status changes (that is when the jobs are rescheduled).
$GLOBALS['ashbsb_next_at_change'] = null;
add_action(
	'ashbsb_status_changed',
	static function ( $id, $from, $to ) use ( $ashbsb_id ) {
		if ( (int) $id === $ashbsb_id && 'trial' === $from && 'active' === $to ) {
			$GLOBALS['ashbsb_next_at_change'] = Subscription::get_fresh( $ashbsb_id )->next_payment();
		}
	},
	10,
	3
);

$ashbsb_ren = Runner::run( $ashbsb_id );
ashbsb_check( $ashbsb_ren instanceof WC_Order, 'trial-end renewal made' );
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_id )->status(), 'trial ended' );
$ashbsb_seen = $GLOBALS['ashbsb_next_at_change'];
ashbsb_check(
	$ashbsb_seen instanceof DateTimeImmutable && $ashbsb_seen > new DateTimeImmutable( 'now', $ashbsb_utc ),
	'next payment already moved on when the trial ended, got ' . ( $ashbsb_seen instanceof DateTimeImmutable ? $ashbsb_seen->format( 'c' ) : 'none' )
);

// A second runner picking up the job straight away must not call the new renewal unpaid.
ashbsb_check( null === Runner::run( $ashbsb_id ), 'no second renewal' );
ashbsb_check( 'active' === Subscription::get_fresh( $ashbsb_id )->status(), 'still active, not past due' );

echo "OK review-a-trial-advance\n";
