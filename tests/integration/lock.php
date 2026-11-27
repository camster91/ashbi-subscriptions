<?php
/**
 * Integration: the renewal lock lets exactly one process bill a given date.
 *
 * Run: wp eval-file wp-content/plugins/ashbi-subscriptions/tests/integration/lock.php
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\RenewalLock;

require __DIR__ . '/helpers.php';

global $wpdb;

// Clean slate so the script can run twice on the same site.
foreach ( array( 501, 502, 503, 777 ) as $ashbsb_pid ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_ashbsb_lock_' . $ashbsb_pid . '_' ) . '%' ) );
}
wp_cache_flush();

$ashbsb_due = new DateTimeImmutable( '2027-02-28 05:00:00', new DateTimeZone( 'America/Toronto' ) );
ashbsb_check( '_ashbsb_lock_501_20270228100000' === RenewalLock::name( 501, $ashbsb_due ), 'name uses UTC' );
ashbsb_check( RenewalLock::take( 501, $ashbsb_due ), 'first take wins' );
ashbsb_check( ! RenewalLock::take( 501, $ashbsb_due ), 'second take loses' );
ashbsb_check( RenewalLock::take( 502, $ashbsb_due ), 'other subscription unaffected' );
ashbsb_check( RenewalLock::take( 501, $ashbsb_due->modify( '+1 month' ) ), 'next billing date is a new lock' );

$ashbsb_autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", RenewalLock::name( 501, $ashbsb_due ) ) );
ashbsb_check( in_array( $ashbsb_autoload, array( 'no', 'off' ), true ), 'not autoloaded, got ' . var_export( $ashbsb_autoload, true ) );

ashbsb_check( 0 === RenewalLock::order_for( 501, $ashbsb_due ), 'no order yet' );
ashbsb_check( 0 === RenewalLock::order_for( 503, $ashbsb_due ), 'no lock means no order' );
RenewalLock::attach_order( 501, $ashbsb_due, 9001 );
ashbsb_check( 9001 === RenewalLock::order_for( 501, $ashbsb_due ), 'order attached' );
RenewalLock::release( 501, $ashbsb_due );
ashbsb_check( ! RenewalLock::take( 501, $ashbsb_due ), 'lock with an order is kept' );
ashbsb_check( 9001 === RenewalLock::order_for( 501, $ashbsb_due ), 'order still attached after release' );
RenewalLock::release( 502, $ashbsb_due );
ashbsb_check( RenewalLock::take( 502, $ashbsb_due ), 'lock without an order can be released' );

// Review Focus 2: two real processes race for the same lock. Each child boots WordPress, then sleeps
// until the same moment before calling take(), so the two INSERTs really land together. Repeated on fresh dates.
for ( $ashbsb_round = 1; $ashbsb_round <= 10; $ashbsb_round++ ) {
	$ashbsb_at   = sprintf( '%.3F', microtime( true ) + 3 );
	$ashbsb_when = sprintf( '2027-05-%02d 00:00:00', $ashbsb_round );
	$ashbsb_code = 'time_sleep_until( ' . $ashbsb_at . ' ); echo \Ashbi\Subscriptions\RenewalLock::take( 777, new DateTimeImmutable( "' . $ashbsb_when . '", new DateTimeZone( "UTC" ) ) ) ? "ASHBSB_WIN" : "ASHBSB_LOSE";';
	$ashbsb_cmd  = 'wp eval ' . escapeshellarg( $ashbsb_code ) . ' --allow-root 2>/dev/null';
	$ashbsb_a    = popen( $ashbsb_cmd, 'r' );
	$ashbsb_b    = popen( $ashbsb_cmd, 'r' );
	$ashbsb_out  = stream_get_contents( $ashbsb_a ) . stream_get_contents( $ashbsb_b );
	pclose( $ashbsb_a );
	pclose( $ashbsb_b );
	ashbsb_check( 1 === substr_count( $ashbsb_out, 'ASHBSB_WIN' ) && 1 === substr_count( $ashbsb_out, 'ASHBSB_LOSE' ), "round $ashbsb_round: one winner, got " . $ashbsb_out );
}

echo "OK lock\n";
