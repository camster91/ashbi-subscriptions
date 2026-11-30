<?php
/**
 * Integration: every status or date change leaves exactly one renewal job at the right time.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

$ashbsb_utc  = new DateTimeZone( 'UTC' );
$ashbsb_next = new DateTimeImmutable( '+20 days 10:00', $ashbsb_utc );
$ashbsb_jobs = static function ( int $id, string $hook ): array {
	return array_values( as_get_scheduled_actions( array( 'hook' => $hook, 'args' => array( $id ), 'group' => 'ashbsb', 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) );
};
$ashbsb_when = static fn( int $id, string $hook = 'ashbsb_renew' ): ?int => Schedule::next_job( $id, $hook );
update_option( 'ashbsb_reminder_days', 3 );

$ashbsb_sub = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'week', 2 ), (int) $ashbsb_next->format( 'j' ), 'active', $ashbsb_next, 'T' );
$ashbsb_id  = $ashbsb_sub->id();
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) ), 'start: one renew job' );
ashbsb_check( $ashbsb_next->getTimestamp() === $ashbsb_when( $ashbsb_id ), 'renew job at the next payment' );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ) ) && $ashbsb_next->getTimestamp() - 3 * DAY_IN_SECONDS === $ashbsb_when( $ashbsb_id, 'ashbsb_remind' ), 'one reminder 3 days before' );

// Moving the date moves both, still one of each.
$ashbsb_moved = $ashbsb_next->modify( '+5 days' );
$ashbsb_sub->set_next_payment( $ashbsb_moved );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) ) && $ashbsb_moved->getTimestamp() === $ashbsb_when( $ashbsb_id ), 'renew job moved' );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ) ) && $ashbsb_moved->getTimestamp() - 3 * DAY_IN_SECONDS === $ashbsb_when( $ashbsb_id, 'ashbsb_remind' ), 'reminder moved' );

// Paused: no job; paused until a date: one job then, no reminder.
$ashbsb_sub->move_to( 'paused' );
ashbsb_check( array() === $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) && array() === $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ), 'paused: no jobs' );
$ashbsb_until = $ashbsb_next->modify( '+40 days' );
Subscription::get( $ashbsb_id )->set_pause_until( $ashbsb_until );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) ) && $ashbsb_until->getTimestamp() === $ashbsb_when( $ashbsb_id ), 'timed pause: one job at the resume time' );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ) ) && $ashbsb_until->getTimestamp() - 3 * DAY_IN_SECONDS === $ashbsb_when( $ashbsb_id, 'ashbsb_remind' ), 'timed pause: reminder before the restart' );

// Pending cancel: a job at period end to finish the cancel, no reminder.
Subscription::get( $ashbsb_id )->move_to( 'active' );
Subscription::get( $ashbsb_id )->set_pause_until( null );
Subscription::get( $ashbsb_id )->move_to( 'pending_cancel' );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) ) && $ashbsb_moved->getTimestamp() === $ashbsb_when( $ashbsb_id ), 'pending cancel: one job at period end' );
ashbsb_check( array() === $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ), 'pending cancel: no reminder' );

// Cancelled: nothing.
Subscription::get( $ashbsb_id )->move_to( 'cancelled' );
ashbsb_check( array() === $ashbsb_jobs( $ashbsb_id, 'ashbsb_renew' ) && array() === $ashbsb_jobs( $ashbsb_id, 'ashbsb_remind' ), 'cancelled: no jobs' );

// Reminders off, and reminders that would be in the past.
update_option( 'ashbsb_reminder_days', 0 );
$ashbsb_off = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'week', 2 ), 1, 'active', $ashbsb_next, 'T' );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_off->id(), 'ashbsb_renew' ) ) && array() === $ashbsb_jobs( $ashbsb_off->id(), 'ashbsb_remind' ), 'reminders off: renew job only' );
update_option( 'ashbsb_reminder_days', 3 );
$ashbsb_soon = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'week', 2 ), 1, 'active', new DateTimeImmutable( '+1 day', $ashbsb_utc ), 'T' );
ashbsb_check( array() === $ashbsb_jobs( $ashbsb_soon->id(), 'ashbsb_remind' ), 'no reminder scheduled in the past' );

// Running sync again never duplicates.
Schedule::sync( $ashbsb_soon->id() );
Schedule::sync( $ashbsb_soon->id() );
ashbsb_check( 1 === count( $ashbsb_jobs( $ashbsb_soon->id(), 'ashbsb_renew' ) ), 'sync is idempotent' );

// The hourly sweep is scheduled once.
do_action( 'init' );
do_action( 'init' );
ashbsb_check( 1 === count( as_get_scheduled_actions( array( 'hook' => 'ashbsb_sweep', 'group' => 'ashbsb', 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ), 'one hourly sweep' );

echo "OK schedule\n";
