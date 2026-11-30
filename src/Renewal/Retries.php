<?php
/**
 * Retries declined automatic renewal payments on a schedule, then stops at past due.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Stripe\Charger;
use Ashbi\Subscriptions\Subscription;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Retry state lives on the renewal order: when it first failed and how many retries were scheduled.
 */
final class Retries {

	public const HOOK          = 'ashbsb_retry';
	public const FIRST_FAILURE = '_ashbsb_first_failure';
	public const COUNT         = '_ashbsb_retry_count';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( 'ashbsb_renewal_failed', array( self::class, 'after_failure' ), 10, 2 );
		add_action( self::HOOK, array( self::class, 'run_job' ) );
	}

	/**
	 * A charge was declined: schedule the next retry, or put the subscription on hold (past due).
	 *
	 * @param WC_Order     $renewal Renewal order.
	 * @param Subscription $sub     Subscription.
	 */
	public static function after_failure( $renewal, $sub ): void {
		if ( ! $renewal instanceof WC_Order || ! $sub instanceof Subscription ) {
			return;
		}
		$renewal = wc_get_order( $renewal->get_id() );
		if ( ! $renewal instanceof WC_Order || $renewal->is_paid() ) {
			return;
		}
		$first = (int) $renewal->get_meta( self::FIRST_FAILURE );
		if ( $first <= 0 ) {
			$first = time();
			$renewal->update_meta_data( self::FIRST_FAILURE, (string) $first );
		}
		$count = (int) $renewal->get_meta( self::COUNT );
		$days  = Settings::retry_days();

		if ( $count < count( $days ) && function_exists( 'as_schedule_single_action' ) ) {
			$at = $first + $days[ $count ] * DAY_IN_SECONDS;
			$renewal->update_meta_data( self::COUNT, (string) ( $count + 1 ) );
			$renewal->save();
			as_unschedule_all_actions( self::HOOK, array( $renewal->get_id() ), Schedule::GROUP );
			as_schedule_single_action( $at, self::HOOK, array( $renewal->get_id() ), Schedule::GROUP );
			$renewal->add_order_note(
				sprintf(
					/* translators: 1: retry number, 2: number of retries, 3: date. */
					__( 'Renewal payment declined. Retry %1$d of %2$d on %3$s.', 'ashbi-subscriptions' ),
					$count + 1,
					count( $days ),
					wp_date( (string) get_option( 'date_format' ), $at )
				)
			);
			return;
		}

		$renewal->save();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $renewal->get_id() ), Schedule::GROUP );
		}
		Subscription::get_fresh( $sub->id() )?->move_to(
			Status::PAST_DUE,
			sprintf(
				/* translators: %d: renewal order number. */
				__( 'renewal order #%d could not be charged', 'ashbi-subscriptions' ),
				$renewal->get_id()
			)
		);
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param int $renewal_id Renewal order ID.
	 */
	public static function run_job( $renewal_id ): void {
		self::run( (int) $renewal_id );
	}

	/**
	 * Retry one renewal payment, unless it no longer should be charged.
	 *
	 * @param int $renewal_id Renewal order ID.
	 */
	public static function run( int $renewal_id ): void {
		$key = 'pay-' . $renewal_id;
		if ( ! Mutex::acquire( $key ) ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, self::HOOK, array( $renewal_id ), Schedule::GROUP );
			}
			return;
		}
		try {
			$renewal = wc_get_order( $renewal_id );
			if ( ! $renewal instanceof WC_Order || $renewal->is_paid() || ! $renewal->has_status( array( 'pending', 'failed' ) ) ) {
				return;
			}
			$sub = Subscription::get_fresh( (int) $renewal->get_meta( Subscription::PARENT ) );
			if ( null === $sub || ! Status::is_billable( $sub->status() ) ) {
				return; // Cancelled, paused or already past due: never charge.
			}
			$payer = Runner::payer( $sub );
			if ( ! $payer instanceof AutoPayer ) {
				return;
			}
			$outcome = $payer->charger()->charge( $renewal );
			if ( Charger::BUSY === $outcome ) {
				as_unschedule_all_actions( self::HOOK, array( $renewal_id ), Schedule::GROUP );
				as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK, array( $renewal_id ), Schedule::GROUP );
				$renewal->add_order_note( __( 'The customer is paying this order; the automatic retry waits an hour.', 'ashbi-subscriptions' ) );
				return;
			}
			AutoPayer::handle( $outcome, $renewal, $sub );
		} finally {
			Mutex::release( $key );
		}
	}
}
