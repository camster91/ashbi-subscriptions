<?php
/**
 * The only place a renewal happens.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\RenewalLock;
use Ashbi\Subscriptions\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a subscription's due work: finish an end-of-period cancel, end a timed pause, or renew once.
 */
final class Runner {

	/**
	 * Action Scheduler callback for ashbsb_renew.
	 *
	 * @param int $sub_id Subscription ID.
	 */
	public static function run_job( $sub_id ): void {
		self::run( (int) $sub_id );
	}

	/**
	 * Action Scheduler callback for ashbsb_remind. The reminder email listens to this action.
	 *
	 * @param int $sub_id Subscription ID.
	 */
	public static function remind_job( $sub_id ): void {
		$sub = Subscription::get_fresh( (int) $sub_id );
		if ( null !== $sub && Status::is_billable( $sub->status() ) && null !== $sub->next_payment() ) {
			do_action( 'ashbsb_renewal_reminder', $sub );
		}
	}

	/**
	 * Action Scheduler callback for the hourly sweep.
	 */
	public static function sweep_job(): void {
		self::sweep();
	}

	/**
	 * Renew every billable subscription that is due (a safety net for missed jobs).
	 *
	 * @param DateTimeImmutable|null $now Now.
	 * @return int Renewal orders created.
	 */
	public static function sweep( ?DateTimeImmutable $now = null ): int {
		$now  = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$made = 0;
		foreach ( Subscription::due( $now, 50 ) as $sub ) {
			if ( null !== self::run( $sub->id(), $now ) ) {
				++$made;
			}
		}
		return $made;
	}

	/**
	 * Do a subscription's due work.
	 *
	 * @param int                    $sub_id Subscription ID.
	 * @param DateTimeImmutable|null $now    Now.
	 * @return WC_Order|null The renewal order created by this run, or null.
	 */
	public static function run( int $sub_id, ?DateTimeImmutable $now = null ): ?WC_Order {
		$now = ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$sub = Subscription::get_fresh( $sub_id );
		if ( null === $sub ) {
			return null;
		}
		$status = $sub->status();
		$next   = $sub->next_payment();

		if ( Status::PAUSED === $status ) {
			$until = $sub->pause_until();
			if ( null === $until || $until > $now || ! $sub->move_to( Status::ACTIVE, __( 'pause ended', 'ashbi-subscriptions' ) ) ) {
				return null;
			}
			$sub = Subscription::get_fresh( $sub_id );
			$sub->set_pause_until( null );
			$sub->set_next_payment( $until ); // Renew at the resume date, then on schedule.
			$sub    = Subscription::get_fresh( $sub_id );
			$status = $sub->status();
			$next   = $sub->next_payment();
		}

		if ( Status::PENDING_CANCEL === $status ) {
			if ( null !== $next && $next <= $now && $sub->move_to( Status::CANCELLED, __( 'the paid period ended', 'ashbi-subscriptions' ) ) ) {
				Subscription::get_fresh( $sub_id )->set_next_payment( null );
			}
			return null;
		}

		if ( ! Status::is_billable( $status ) || null === $next || $next > $now ) {
			Schedule::sync( $sub_id );
			return null;
		}

		return self::renew( $sub, $next );
	}

	/**
	 * Renew for one billing date, once.
	 *
	 * @param Subscription      $sub Due billable subscription.
	 * @param DateTimeImmutable $due The billing date.
	 */
	private static function renew( Subscription $sub, DateTimeImmutable $due ): ?WC_Order {
		if ( ! RenewalLock::take( $sub->id(), $due ) ) {
			return null; // Another job has (or is making) this renewal.
		}

		// Re-check under the lock: the subscription may have changed since it was read.
		$sub = Subscription::get_fresh( $sub->id() );
		if ( null === $sub || ! Status::is_billable( $sub->status() ) || null === $sub->next_payment() || $sub->next_payment() != $due ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- compares instants.
			if ( null !== $sub ) {
				RenewalLock::release( $sub->id(), $due );
			}
			return null;
		}

		try {
			$renewal = RenewalFactory::create( $sub, $due );
		} catch ( \Throwable $e ) {
			RenewalLock::release( $sub->id(), $due );
			self::log_failure( $sub, $e );
			return null;
		}
		RenewalLock::attach_order( $sub->id(), $due, $renewal->get_id() );

		if ( Status::TRIAL === $sub->status() ) {
			$sub->move_to( Status::ACTIVE, __( 'free trial ended', 'ashbi-subscriptions' ) );
		}
		$sub = Subscription::get_fresh( $sub->id() );
		$sub->set_next_payment( $sub->frequency()->next( $due, $sub->anchor_day() ) );

		try {
			self::payer( $sub )->pay( $renewal, $sub );
		} catch ( \Throwable $e ) {
			self::log_failure( $sub, $e );
		}
		return $renewal;
	}

	/**
	 * The payment method for renewals. Plan 5 adds Stripe through the ashbsb_payer filter.
	 *
	 * @param Subscription $sub Subscription.
	 */
	public static function payer( Subscription $sub ): Payer {
		$payer = apply_filters( 'ashbsb_payer', new ManualPayer(), $sub );
		return $payer instanceof Payer ? $payer : new ManualPayer();
	}

	/**
	 * Note and log a renewal problem.
	 *
	 * @param Subscription $sub Subscription.
	 * @param \Throwable   $e   Problem.
	 */
	private static function log_failure( Subscription $sub, \Throwable $e ): void {
		try {
			$sub->order()->add_order_note( __( 'A renewal could not be completed. It will be tried again by the hourly check.', 'ashbi-subscriptions' ) );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the log below still records it.
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'Renewal failed for subscription ' . $sub->id() . ': ' . $e->getMessage(), array( 'source' => 'ashbi-subscriptions' ) );
		}
	}
}
