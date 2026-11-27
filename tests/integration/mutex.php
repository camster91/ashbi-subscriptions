<?php
/**
 * Integration: the short per-subscription mutex used around status changes.
 *
 * Run: wp eval-file wp-content/plugins/ashbi-subscriptions/tests/integration/mutex.php
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Mutex;

require __DIR__ . '/helpers.php';

global $wpdb;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_ashbsb_mutex_test-' ) . '%' ) );

ashbsb_check( '_ashbsb_mutex_test-1' === Mutex::name( 'test-1' ), 'name' );
ashbsb_check( Mutex::acquire( 'test-1', 30, 0 ), 'first acquire wins' );
ashbsb_check( ! Mutex::acquire( 'test-1', 30, 0 ), 'second acquire loses' );
$ashbsb_t = microtime( true );
ashbsb_check( ! Mutex::acquire( 'test-1', 30, 300 ), 'waiting acquire still loses while held' );
ashbsb_check( microtime( true ) - $ashbsb_t >= 0.25, 'it waited' );
Mutex::release( 'test-1' );
ashbsb_check( Mutex::acquire( 'test-1', 30, 0 ), 'free after release' );
Mutex::release( 'test-1' );

// A mutex left behind by a crashed request expires.
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Mutex::name( 'test-2' ), (string) ( time() - 120 ) ) );
ashbsb_check( Mutex::acquire( 'test-2', 30, 0 ), 'expired mutex is reclaimed' );
ashbsb_check( ! Mutex::acquire( 'test-2', 30, 0 ), 'reclaimed mutex is held' );
Mutex::release( 'test-2' );

echo "OK mutex\n";
