<?php
/**
 * The only place a renewal happens.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Admin\Settings;
use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Mutex;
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
		$days = Settings::reminder_days();
		$sub  = Subscription::get_fresh( (int) $sub_id );
		$when = null !== $sub ? Schedule::billing_time( $sub ) : null;
		if ( $days <= 0 || null === $when ) {
			return;
		}
		// Only if the reminder still matches the upcoming date (it may have moved since this job was queued).
		$now = time();
		if ( $when->getTimestamp() <= $now || $when->getTimestamp() - $days * DAY_IN_SECONDS > $now + HOUR_IN_SECONDS ) {
			return;
		}
		do_action( 'ashbsb_renewal_reminder', $sub );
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
		// Period-end cancels and timed pauses whose job was missed.
		$cut = $now->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		foreach ( array( Subscription::NEXT => Status::PENDING_CANCEL, Subscription::PAUSE_UNTIL => Status::PAUSED ) as $key => $status ) {
			$ids = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'limit'        => 50,
					'return'       => 'ids',
					'meta_key'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query, hourly.
					'meta_value'   => $cut, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query, hourly.
					'meta_compare' => '<=',
				)
			);
			foreach ( (array) $ids as $id ) {
				$sub = Subscription::get( (int) $id );
				if ( null !== $sub && $status === $sub->status() ) {
					self::run( $sub->id(), $now );
				}
			}
		}
		// Past due with nothing unpaid: a reactivation that was missed (lock busy, or paid mid-decline).
		$stuck = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 50,
				'return'     => 'ids',
				'meta_key'   => Subscription::STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query, hourly.
				'meta_value' => Status::PAST_DUE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query, hourly.
			)
		);
		foreach ( (array) $stuck as $id ) {
			PaymentEvents::reactivate( (int) $id, __( 'nothing is unpaid any more', 'ashbi-subscriptions' ) );
		}
		// Lock rows that can no longer matter.
		RenewalLock::prune( $now );
		Mutex::prune();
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
		if ( $sub->first_order_ended() ) {
			// The first order is in the trash (or cancelled/refunded) and its hook didn't end the subscription.
			if ( ! Status::is_ended( $sub->status() ) && ! $sub->move_to( Status::CANCELLED, __( 'the first order was trashed, cancelled or refunded', 'ashbi-subscriptions' ) ) ) {
				self::retry_soon( $sub_id );
				return null;
			}
			Schedule::sync( $sub_id ); // Clears its jobs.
			return null;
		}

		$status = $sub->status();
		$next   = $sub->next_payment();

		if ( Status::PAUSED === $status ) {
			$until = $sub->pause_until();
			if ( null === $until || $until > $now ) {
				return null;
			}
			if ( ! $sub->move_to( Status::ACTIVE, __( 'pause ended', 'ashbi-subscriptions' ) ) ) {
				self::retry_soon( $sub_id ); // Someone else is changing it right now.
				return null;
			}
			$sub = Subscription::get_fresh( $sub_id );
			$sub->set_pause_until( null );
			// Keep the paid-up date if the pause ended before it; otherwise bill when the pause ends.
			if ( null === $next || $next < $until ) {
				Subscription::get_fresh( $sub_id )->set_next_payment( $until );
			}
			$sub    = Subscription::get_fresh( $sub_id );
			$status = $sub->status();
			$next   = $sub->next_payment();
		}

		if ( Status::PENDING_CANCEL === $status ) {
			if ( null !== $next && $next <= $now && ! $sub->move_to( Status::CANCELLED, __( 'the paid period ended', 'ashbi-subscriptions' ) ) ) {
				self::retry_soon( $sub_id );
			}
			return null;
		}

		if ( ! Status::is_billable( $status ) || null === $next || $next > $now ) {
			Schedule::sync( $sub_id );
			return null;
		}

		// An earlier renewal is still unpaid: stop here instead of stacking another one.
		$unpaid = $sub->unpaid_renewal_id();
		if ( $unpaid > 0 ) {
			$sub->move_to(
				Status::PAST_DUE,
				sprintf(
					/* translators: %d: renewal order number. */
					__( 'renewal order #%d is unpaid', 'ashbi-subscriptions' ),
					$unpaid
				)
			);
			return null;
		}

		return self::renew( $sub, $next, $now );
	}

	/**
	 * Renew for one billing date, once.
	 *
	 * @param Subscription      $sub Due billable subscription.
	 * @param DateTimeImmutable $due The billing date.
	 * @param DateTimeImmutable $now Now.
	 */
	private static function renew( Subscription $sub, DateTimeImmutable $due, DateTimeImmutable $now ): ?WC_Order {
		if ( ! RenewalLock::take( $sub->id(), $due ) ) {
			// Another job has (or is making) this renewal. If its order exists but the date never moved on
			// (a crash, or the date was set back onto a billed date), move the date on so nothing gets stuck.
			$existing = RenewalLock::order_for( $sub->id(), $due );
			$fresh    = Subscription::get_fresh( $sub->id() );
			if ( $existing > 0 && null !== $fresh && null !== $fresh->next_payment() && $fresh->next_payment() == $due ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares instants.
				self::advance( $fresh, $due, $now );
				$fresh->order()->add_order_note(
					sprintf(
						/* translators: %d: renewal order number. */
						__( 'Next payment moved on: renewal order #%d already exists for that date.', 'ashbi-subscriptions' ),
						$existing
					)
				);
			}
			return null;
		}

		// Re-check under the lock: the subscription may have changed since it was read.
		$sub = Subscription::get_fresh( $sub->id() );
		if ( null === $sub || ! Status::is_billable( $sub->status() ) || $sub->first_order_ended() || null === $sub->next_payment() || $sub->next_payment() != $due ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- compares instants.
			if ( null !== $sub ) {
				RenewalLock::release( $sub->id(), $due );
			}
			return null;
		}

		$created = 0;
		try {
			$renewal = RenewalFactory::create(
				$sub,
				$due,
				static function ( int $order_id ) use ( $sub, $due, &$created ): void {
					$created = $order_id;
					RenewalLock::attach_order( $sub->id(), $due, $order_id ); // From here on the date is taken by this order.
				}
			);
		} catch ( \Throwable $e ) {
			self::undo_partial( $sub, $due, $created );
			self::log_failure( $sub, $e );
			return null;
		}

		if ( Status::TRIAL === $sub->status() ) {
			$sub->move_to( Status::ACTIVE, __( 'free trial ended', 'ashbi-subscriptions' ) );
		}
		self::advance( Subscription::get_fresh( $sub->id() ), $due, $now );

		// Another request may have cancelled the subscription (and with it this renewal) meanwhile: never ask for payment then.
		if ( ! self::may_charge( $renewal ) ) {
			return $renewal;
		}
		try {
			self::payer( $sub )->pay( $renewal, $sub );
		} catch ( \Throwable $e ) {
			self::log_failure( $sub, $e );
		}
		return $renewal;
	}

	/**
	 * Whether a renewal order may be charged (or its payment requested) now: it is still unpaid (pending or failed)
	 * and its subscription is still billable, with its first order not trashed, cancelled or refunded.
	 *
	 * @param WC_Order $renewal Renewal order.
	 */
	public static function may_charge( WC_Order $renewal ): bool {
		$fresh = wc_get_order( $renewal->get_id() );
		if ( ! $fresh instanceof WC_Order || $fresh->is_paid() || ! $fresh->has_status( array( 'pending', 'failed' ) ) ) {
			return false;
		}
		$sub = Subscription::get_fresh( (int) $fresh->get_meta( Subscription::PARENT ) );
		return null !== $sub && Status::is_billable( $sub->status() ) && ! $sub->first_order_ended();
	}

	/**
	 * Move the next payment one period past the due date, skipping (not billing) any periods already in the past.
	 * Also used when a past-due subscription is paid up.
	 *
	 * @param Subscription      $sub Subscription.
	 * @param DateTimeImmutable $due The date just billed.
	 * @param DateTimeImmutable $now Now.
	 */
	public static function advance( Subscription $sub, DateTimeImmutable $due, DateTimeImmutable $now ): void {
		$next    = $sub->frequency()->next( $due, $sub->anchor_day() );
		$skipped = array();
		while ( $next <= $now && count( $skipped ) < 400 ) {
			$skipped[] = $next;
			$next      = $sub->frequency()->next( $next, $sub->anchor_day() );
		}
		$sub->set_next_payment( $next );
		if ( array() !== $skipped ) {
			$sub->order()->add_order_note(
				sprintf(
					/* translators: 1: list of dates, 2: next payment date. */
					__( 'Renewals were late, so these dates were skipped instead of billed all at once: %1$s. Next payment: %2$s.', 'ashbi-subscriptions' ),
					implode( ', ', array_map( static fn( DateTimeImmutable $d ): string => (string) wp_date( (string) get_option( 'date_format' ), $d->getTimestamp() ), $skipped ) ),
					(string) wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() )
				)
			);
		}
	}

	/**
	 * After a failure: remove a half-built renewal order and free its billing date so a later run can renew cleanly.
	 * If the order can't be removed, the date stays taken by it (no second order) and the stuck-date repair applies.
	 *
	 * @param Subscription      $sub     Subscription.
	 * @param DateTimeImmutable $due     Billing date.
	 * @param int               $created Order ID created by this run, or 0.
	 */
	private static function undo_partial( Subscription $sub, DateTimeImmutable $due, int $created ): void {
		try {
			$order = $created > 0 ? wc_get_order( $created ) : false;
			if ( $order instanceof WC_Order ) {
				$order->delete( true );
				RenewalLock::attach_order( $sub->id(), $due, 0 );
			}
			RenewalLock::release( $sub->id(), $due );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- keep the date taken rather than risk a second order.
		}
	}

	/**
	 * Try again in a few minutes (used when another request holds the subscription).
	 *
	 * @param int $sub_id Subscription ID.
	 */
	private static function retry_soon( int $sub_id ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, Schedule::RENEW, array( $sub_id ), Schedule::GROUP );
		}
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
			$sub->order()->add_order_note( __( 'A renewal could not be completed. It will be tried again by the hourly check; see WooCommerce → Status → Logs (ashbi-subscriptions) for details.', 'ashbi-subscriptions' ) );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the log below still records it.
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'Renewal failed for subscription ' . $sub->id() . ': ' . $e->getMessage(), array( 'source' => 'ashbi-subscriptions' ) );
		}
	}
}
