<?php
/**
 * Integration: renewal lock rows and abandoned mutex rows are pruned once they can't matter any more,
 * and a lock that still guards a billing date is never removed.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\RenewalLock;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_at   = static fn( string $rel ): DateTimeImmutable => new DateTimeImmutable( $rel, $ashbsb_utc );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Lock prune' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->set_virtual( true );
$ashbsb_prod->save();
$ashbsb_make = static function ( string $status, DateTimeImmutable $next ) use ( $ashbsb_prod ): Subscription {
	$o    = wc_create_order( array( 'customer_id' => 1 ) );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '1_month' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	$o->set_payment_method( 'cheque' );
	$o->calculate_totals();
	$o->save();
	return Subscription::start( $o, Frequency::from( 'month', 1 ), 1, $status, $next, 'T' );
};
$ashbsb_billed = static function ( int $id, DateTimeImmutable $due, int $order = 4242 ): void {
	ashbsb_check( RenewalLock::take( $id, $due ), 'setup: take ' . $due->format( 'c' ) );
	RenewalLock::attach_order( $id, $due, $order );
};
$ashbsb_raw_claim = static function ( int $id, DateTimeImmutable $due, string $taken_at ) use ( $wpdb ): void {
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", RenewalLock::name( $id, $due ), wp_json_encode( array( 'order_id' => 0, 'at' => $taken_at ) ) ) ); // phpcs:ignore WordPress.DB
};
$ashbsb_prune_all = static function (): void {
	for ( $i = 0; $i < 30; $i++ ) {
		RenewalLock::prune();
	}
	Mutex::prune();
};

// A live subscription, next payment in 10 days.
$ashbsb_live = $ashbsb_make( 'active', $ashbsb_at( '+10 days' ) );
$ashbsb_next = Subscription::get_fresh( $ashbsb_live->id() )->next_payment();
$ashbsb_old  = $ashbsb_at( '-40 days' );
$ashbsb_new  = $ashbsb_at( '-1 day' );
$ashbsb_fut  = $ashbsb_at( '+20 days' );
$ashbsb_billed( $ashbsb_live->id(), $ashbsb_old );    // Billed long ago: can't be billed again. Pruned.
$ashbsb_billed( $ashbsb_live->id(), $ashbsb_new );    // Billed yesterday: kept for a while.
$ashbsb_billed( $ashbsb_live->id(), $ashbsb_next );   // The current next payment: always kept.
ashbsb_check( RenewalLock::take( $ashbsb_live->id(), $ashbsb_fut ), 'setup: fresh claim' ); // A claim in progress: kept.
$ashbsb_stale_due = $ashbsb_at( '+40 days' );
$ashbsb_raw_claim( $ashbsb_live->id(), $ashbsb_stale_due, gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ); // Abandoned by a crash: pruned.

// A renewal order was made but the date never moved on (a crash): its lock is what stops a second order. Kept.
$ashbsb_crash     = $ashbsb_make( 'active', $ashbsb_at( '-40 days' ) );
$ashbsb_crash_due = Subscription::get_fresh( $ashbsb_crash->id() )->next_payment();
$ashbsb_billed( $ashbsb_crash->id(), $ashbsb_crash_due );

// A cancelled subscription is never billed again: its locks go.
$ashbsb_gone = $ashbsb_make( 'active', $ashbsb_at( '+3 days' ) );
$ashbsb_gone_due = Subscription::get_fresh( $ashbsb_gone->id() )->next_payment();
$ashbsb_billed( $ashbsb_gone->id(), $ashbsb_gone_due );
Subscription::get_fresh( $ashbsb_gone->id() )->move_to( 'cancelled' );

// A lock for an order that no longer exists goes.
$ashbsb_missing = 987654321;
$ashbsb_billed( $ashbsb_missing, $ashbsb_at( '+2 days' ) );

// Mutex rows: one abandoned two hours ago (pruned), one held now (kept).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", Mutex::name( 'prune-old' ), Mutex::name( 'prune-held' ) ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Mutex::name( 'prune-old' ), ( time() - 2 * HOUR_IN_SECONDS ) . ':crashed' ) ); // phpcs:ignore WordPress.DB
ashbsb_check( Mutex::acquire( 'prune-held', 30, 0 ), 'setup: held mutex' );

$ashbsb_prune_all();

$ashbsb_row = static fn( string $name ): bool => null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
ashbsb_check( ! RenewalLock::claimed( $ashbsb_live->id(), $ashbsb_old ), 'old billed date before the next payment is pruned' );
ashbsb_check( 4242 === RenewalLock::order_for( $ashbsb_live->id(), $ashbsb_new ), 'recently billed date is kept' );
ashbsb_check( 4242 === RenewalLock::order_for( $ashbsb_live->id(), $ashbsb_next ), 'the current next payment lock is kept' );
ashbsb_check( RenewalLock::claimed( $ashbsb_live->id(), $ashbsb_fut ), 'a fresh claim (in progress) is kept' );
ashbsb_check( ! RenewalLock::claimed( $ashbsb_live->id(), $ashbsb_stale_due ), 'an abandoned claim with no order is pruned' );
ashbsb_check( 4242 === RenewalLock::order_for( $ashbsb_crash->id(), $ashbsb_crash_due ), 'a billed date that is still the next payment is kept, however old' );
ashbsb_check( ! RenewalLock::claimed( $ashbsb_gone->id(), $ashbsb_gone_due ), 'cancelled subscription: lock pruned' );
ashbsb_check( ! RenewalLock::claimed( $ashbsb_missing, $ashbsb_at( '+2 days' ) ), 'missing order: lock pruned' );
ashbsb_check( ! $ashbsb_row( Mutex::name( 'prune-old' ) ), 'abandoned mutex pruned' );
ashbsb_check( $ashbsb_row( Mutex::name( 'prune-held' ) ), 'held mutex kept' );
Mutex::release( 'prune-held' );

// The crash case still repairs itself: no second order, the date moves on.
ashbsb_check( null === Runner::run( $ashbsb_crash->id() ), 'no second renewal for a billed date' );
ashbsb_check( Subscription::get_fresh( $ashbsb_crash->id() )->next_payment() > $ashbsb_at( 'now' ), 'stuck date moved on' );

// The hourly sweep prunes too.
$ashbsb_sweep_due = $ashbsb_at( '+50 days' );
$ashbsb_raw_claim( $ashbsb_live->id(), $ashbsb_sweep_due, gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) );
for ( $i = 0; $i < 30 && RenewalLock::claimed( $ashbsb_live->id(), $ashbsb_sweep_due ); $i++ ) {
	Runner::sweep();
}
ashbsb_check( ! RenewalLock::claimed( $ashbsb_live->id(), $ashbsb_sweep_due ), 'the sweep prunes abandoned claims' );
ashbsb_check( 4242 === RenewalLock::order_for( $ashbsb_live->id(), $ashbsb_next ), 'and keeps the live lock' );

echo "OK lock-prune\n";
