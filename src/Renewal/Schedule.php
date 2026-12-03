<?php
/**
 * Keeps one Action Scheduler job per subscription, in step with its status and dates.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduled jobs. The renewal job also finishes end-of-period cancels and ends timed pauses;
 * an hourly sweep catches anything a missed job left behind.
 */
final class Schedule {

	public const GROUP  = 'ashbsb';
	public const RENEW  = 'ashbsb_renew';
	public const REMIND = 'ashbsb_remind';
	public const SWEEP  = 'ashbsb_sweep';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( Subscription::CHANGED, array( self::class, 'sync' ) );
		add_action( self::RENEW, array( Runner::class, 'run_job' ) );
		add_action( self::REMIND, array( Runner::class, 'remind_job' ) );
		add_action( self::SWEEP, array( Runner::class, 'sweep_job' ) );
		add_action( 'init', array( self::class, 'ensure_sweep' ) );
		add_action( 'ashbsb_status_changed', array( self::class, 'cancel_unpaid_renewals' ), 10, 3 );
	}

	/**
	 * When a subscription is cancelled, its unpaid renewal orders are cancelled too, so no pay link stays open.
	 *
	 * @param int    $id   Subscription ID.
	 * @param string $from Old status.
	 * @param string $to   New status.
	 */
	public static function cancel_unpaid_renewals( $id, $from, $to ): void {
		if ( ! Status::is_ended( (string) $to ) ) {
			return;
		}
		$sub = Subscription::get_fresh( (int) $id );
		foreach ( null !== $sub ? $sub->renewal_ids() : array() as $renewal_id ) {
			$renewal = wc_get_order( $renewal_id );
			if ( $renewal instanceof \WC_Order && $renewal->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
				$renewal->update_status( 'cancelled', __( 'Subscription cancelled, so this unpaid renewal was cancelled too.', 'ashbi-subscriptions' ) );
			}
		}
	}

	/**
	 * Make sure the hourly sweep exists, once.
	 */
	public static function ensure_sweep(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SWEEP, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::SWEEP, array(), self::GROUP, true );
		}
	}

	/**
	 * Replace a subscription's jobs with the ones its current state needs.
	 *
	 * @param int $sub_id Subscription (parent order) ID.
	 */
	public static function sync( $sub_id ): void {
		$sub_id = (int) $sub_id;
		if ( $sub_id <= 0 || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$key = 'sched-' . $sub_id;
		if ( ! Mutex::acquire( $key ) ) {
			return; // Another request is syncing it now; the hourly sweep is the safety net.
		}
		try {
			as_unschedule_all_actions( self::RENEW, array( $sub_id ), self::GROUP );
			as_unschedule_all_actions( self::REMIND, array( $sub_id ), self::GROUP );

			$sub = Subscription::get_fresh( $sub_id );
			if ( null === $sub || $sub->first_order_ended() ) {
				return; // A trashed, cancelled or refunded first order is never billed.
			}
			$status = $sub->status();
			$next   = $sub->next_payment();

			if ( Status::PENDING_CANCEL === $status && null !== $next ) {
				as_schedule_single_action( $next->getTimestamp(), self::RENEW, array( $sub_id ), self::GROUP ); // Finishes the cancel.
			} elseif ( Status::PAUSED === $status && null !== $sub->pause_until() ) {
				as_schedule_single_action( $sub->pause_until()->getTimestamp(), self::RENEW, array( $sub_id ), self::GROUP ); // Ends the pause.
			} elseif ( Status::is_billable( $status ) && null !== $next ) {
				as_schedule_single_action( $next->getTimestamp(), self::RENEW, array( $sub_id ), self::GROUP );
			}
			$bill = self::billing_time( $sub );
			$days = Settings::reminder_days();
			if ( null !== $bill && $days > 0 && $bill->getTimestamp() - $days * DAY_IN_SECONDS > time() ) {
				as_schedule_single_action( $bill->getTimestamp() - $days * DAY_IN_SECONDS, self::REMIND, array( $sub_id ), self::GROUP );
			}
		} finally {
			Mutex::release( $key );
		}
	}

	/**
	 * When the subscription will next be billed, or null if it won't be: the next payment for billable ones;
	 * for a timed pause, the later of the pause end and the next payment (a short pause keeps its paid-up date).
	 *
	 * @param Subscription $sub Subscription.
	 */
	public static function billing_time( Subscription $sub ): ?\DateTimeImmutable {
		$next = $sub->next_payment();
		if ( Status::is_billable( $sub->status() ) ) {
			return $next;
		}
		$until = $sub->pause_until();
		if ( Status::PAUSED === $sub->status() && null !== $until ) {
			return null !== $next && $next > $until ? $next : $until;
		}
		return null;
	}

	/**
	 * Timestamp of a subscription's pending job, or null.
	 *
	 * @param int    $sub_id Subscription ID.
	 * @param string $hook   Job hook.
	 */
	public static function next_job( int $sub_id, string $hook = self::RENEW ): ?int {
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( $hook, array( $sub_id ), self::GROUP ) : false;
		return is_int( $next ) ? $next : null;
	}
}
