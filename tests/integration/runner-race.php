<?php
/**
 * Integration: two processes run the same due renewal at the same instant — one renewal order.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_prod = new WC_Product_Simple();
$ashbsb_prod->set_name( 'Race renewal' );
$ashbsb_prod->set_regular_price( '10' );
$ashbsb_prod->save();
add_filter( 'pre_wp_mail', '__return_true' );

for ( $ashbsb_round = 1; $ashbsb_round <= 5; $ashbsb_round++ ) {
	$o    = wc_create_order( array( 'customer_id' => 1 ) );
	$line = $o->get_item( $o->add_product( $ashbsb_prod, 1 ) );
	$line->update_meta_data( '_ashbsb_frequency', '2_week' );
	$line->update_meta_data( '_ashbsb_unit_price', '10' );
	$line->save();
	$o->save();
	$sub  = Subscription::start( $o, Frequency::from( 'week', 2 ), 1, 'active', new DateTimeImmutable( '2027-06-01 10:00:00', $ashbsb_utc ), 'T' );
	$at   = sprintf( '%.3F', microtime( true ) + 3 );
	$code = 'add_filter( "pre_wp_mail", "__return_true" ); time_sleep_until( ' . $at . ' ); $r = \Ashbi\Subscriptions\Renewal\Runner::run( ' . $sub->id() . ', new DateTimeImmutable( "2027-06-01 10:00:00", new DateTimeZone( "UTC" ) ) ); echo $r ? "ASHBSB_MADE" : "ASHBSB_NONE";';
	$out  = array();
	$runs = array( 'a', 'b' );
	$pipes = array();
	foreach ( $runs as $r ) {
		$runner = getenv( 'ASHBSB_EVAL' );
		$pipes[ $r ] = popen( ( $runner ? $runner : 'wp eval' ) . ' ' . escapeshellarg( $code ) . ( $runner ? '' : ' --allow-root' ) . ' 2>/dev/null', 'r' );
	}
	foreach ( $pipes as $r => $p ) {
		$out[ $r ] = stream_get_contents( $p );
		pclose( $p );
	}
	$joined = implode( ' ', $out );
	$ids    = Subscription::get_fresh( $sub->id() )->renewal_ids();
	ashbsb_check( 1 === count( $ids ), "round $ashbsb_round: one renewal order, got " . count( $ids ) . ' (' . $joined . ')' );
	ashbsb_check( 1 === substr_count( $joined, 'ASHBSB_MADE' ), "round $ashbsb_round: one process made it: $joined" );
}

echo "OK runner-race\n";
