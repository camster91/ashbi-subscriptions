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
	 * Set on a renewal order (UTC time) just before its payment is asked for, so it is never asked twice.
	 */
	public const PAY_REQUESTED = '_ashbsb_payment_requested';

	/**
	 * Set on a subscription once the store has been told it has nothing left to renew.
	 */
	public const NO_LINES_NOTED = '_ashbsb_no_lines_noted';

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
	 * How many subscriptions of each kind one sweep looks at.
	 */
	public const SWEEP_BATCH = 50;

	/**
	 * Option holding where each kind's turn stopped last time (the highest subscription ID looked at).
	 */
	public const SWEEP_CURSOR = 'ashbsb_sweep_cursor';

	/**
	 * The safety net for missed jobs. Each kind of work is looked up on its own, and a cursor moves through each
	 * kind, so subscriptions that stay stuck (a renewal that keeps failing, past due with an unpaid order) can't
	 * crowd out the rest: every eligible subscription is reached within a few runs.
	 *
	 * @param DateTimeImmutable|null $now Now.
	 * @return int Renewal orders created.
	 */
	public static function sweep( ?DateTimeImmutable $now = null ): int {
		$now      = ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$cut      = $now->format( 'Y-m-d H:i:s' );
		$made     = 0;
		$past_due = self::ids( Subscription::STATUS, Status::PAST_DUE );
		$paused   = self::ids( Subscription::STATUS, Status::PAUSED );

		// Due renewals and period-end cancels (past due and paused ones have their own turns below).
		$dated = array_diff( self::ids( Subscription::NEXT, $cut, '<=' ), $past_due, $paused );
		foreach ( self::turn( 'next', $dated ) as $id ) {
			$sub = Subscription::get( $id );
			if ( null === $sub || null === $sub->next_payment() || $sub->next_payment() > $now ) {
				continue;
			}
			if ( Status::is_billable( $sub->status() ) ) {
				if ( null !== self::run( $id, $now ) ) {
					++$made;
				}
			} elseif ( Status::PENDING_CANCEL === $sub->status() ) {
				self::run( $id, $now );
			}
		}

		// Timed pauses that have ended.
		foreach ( self::turn( 'pause', array_intersect( self::ids( Subscription::PAUSE_UNTIL, $cut, '<=' ), $paused ) ) as $id ) {
			self::run( $id, $now );
		}

		// Free trials whose first renewal was made but whose "trial ended" change was lost (the status lock was busy).
		foreach ( self::turn( 'trial', self::ids( Subscription::STATUS, Status::TRIAL ) ) as $id ) {
			$sub = Subscription::get( $id );
			if ( null !== $sub && Status::TRIAL === $sub->status() && array() !== $sub->renewal_ids() ) {
				self::run( $id, $now );
			}
		}

		// Past due with nothing unpaid: a reactivation that was missed (lock busy, or paid mid-decline).
		foreach ( self::turn( 'past_due', $past_due ) as $id ) {
			PaymentEvents::reactivate( $id, __( 'nothing is unpaid any more', 'ashbi-subscriptions' ) );
		}

		// Lock rows that can no longer matter.
		RenewalLock::prune( $now );
		Mutex::prune();
		return $made;
	}

	/**
	 * IDs of subscription (parent) orders matching one meta condition, lowest first.
	 *
	 * @param string $key     Meta key.
	 * @param string $value   Meta value.
	 * @param string $compare Comparison.
	 * @return int[]
	 */
	private static function ids( string $key, string $value, string $compare = '=' ): array {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => -1,
				'return'       => 'ids',
				'meta_key'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query, hourly.
				'meta_value'   => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query, hourly.
				'meta_compare' => $compare,
			)
		);
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * This run's share of one kind: up to SWEEP_BATCH IDs after where the last run stopped, wrapping round.
	 *
	 * @param string $kind Kind of work.
	 * @param int[]  $ids  Every candidate.
	 * @return int[]
	 */
	private static function turn( string $kind, array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		$cursors = get_option( self::SWEEP_CURSOR, array() );
		$cursors = is_array( $cursors ) ? $cursors : array();
		$after   = (int) ( $cursors[ $kind ] ?? 0 );
		$later   = array_values( array_filter( $ids, static fn( int $id ): bool => $id > $after ) );
		$earlier = array_values( array_filter( $ids, static fn( int $id ): bool => $id <= $after ) );
		$batch   = array_slice( array_merge( $later, $earlier ), 0, self::SWEEP_BATCH );
		$next    = count( $ids ) > self::SWEEP_BATCH && array() !== $batch ? (int) end( $batch ) : 0;
		if ( $next !== $after ) {
			$cursors[ $kind ] = $next;
			update_option( self::SWEEP_CURSOR, $cursors, false );
		}
		return $batch;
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

		// A free trial whose first renewal exists has ended, even if that change was blocked by a busy lock.
		if ( Status::TRIAL === $sub->status() && array() !== $sub->renewal_ids() ) {
			if ( ! $sub->move_to( Status::ACTIVE, __( 'free trial ended', 'ashbi-subscriptions' ) ) ) {
				self::retry_soon( $sub_id );
				return null;
			}
			$sub = Subscription::get_fresh( $sub_id );
			if ( null === $sub ) {
				return null;
			}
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

		$unpaid = $sub->unpaid_renewal_id();
		// The unpaid order is this billing date's own renewal: an earlier run stopped after saving it (a crash or
		// timeout), or is still finishing it. Carry on from there rather than call it overdue.
		$order = $unpaid > 0 ? wc_get_order( $unpaid ) : false;
		if ( $order instanceof WC_Order && self::is_renewal_for( $sub, $order, $next ) ) {
			self::resume( $sub, $order, $next, $now );
			return null;
		}
		// An earlier renewal is still unpaid: stop here instead of stacking another one.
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
			if ( RenewalFactory::NO_LINES === $e->getCode() ) {
				self::note_no_lines( $sub );
			} else {
				self::log_failure( $sub, $e );
			}
			return null;
		}
		if ( $sub->order()->meta_exists( self::NO_LINES_NOTED ) ) {
			$sub->order()->delete_meta_data( self::NO_LINES_NOTED );
			$sub->order()->save();
		}

		// Move the date on before the trial ends: the status change reschedules the jobs, and with the old (past)
		// date still saved it would queue one that runs at once and finds this new renewal unpaid.
		self::advance( Subscription::get_fresh( $sub->id() ), $due, $now );
		// If the status lock is busy, the trial stays labelled as a trial for now: retry in a few minutes
		// (run() finishes it, and the hourly sweep covers a lost retry). Queued after advance(), whose
		// reschedule would otherwise remove it.
		$trial_left = Status::TRIAL === $sub->status() && ! $sub->move_to( Status::ACTIVE, __( 'free trial ended', 'ashbi-subscriptions' ) );
		if ( $trial_left ) {
			self::retry_soon( $sub->id() );
		}

		self::request_payment( $sub, $renewal );
		return $renewal;
	}

	/**
	 * Whether an order is the renewal for a subscription's billing date.
	 *
	 * @param Subscription      $sub   Subscription.
	 * @param WC_Order          $order Renewal order.
	 * @param DateTimeImmutable $due   Billing date.
	 */
	private static function is_renewal_for( Subscription $sub, WC_Order $order, DateTimeImmutable $due ): bool {
		return (string) $order->get_meta( RenewalFactory::DUE ) === $due->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )
			|| RenewalLock::order_for( $sub->id(), $due ) === (int) $order->get_id();
	}

	/**
	 * Finish a renewal that an earlier run saved but didn't finish: move the date on and, if nobody has been asked
	 * to pay it yet, ask now (once; request_payment() makes sure of that).
	 *
	 * @param Subscription      $sub     Subscription.
	 * @param WC_Order          $renewal This billing date's unpaid renewal.
	 * @param DateTimeImmutable $due     Billing date.
	 * @param DateTimeImmutable $now     Now.
	 */
	private static function resume( Subscription $sub, WC_Order $renewal, DateTimeImmutable $due, DateTimeImmutable $now ): void {
		$fresh = Subscription::get_fresh( $sub->id() );
		if ( null === $fresh ) {
			return;
		}
		if ( null !== $fresh->next_payment() && $fresh->next_payment() == $due ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compares instants.
			self::advance( $fresh, $due, $now );
		}
		if ( self::payment_requested( $renewal ) ) {
			return; // Already charged or invoiced: retries and the customer take it from here.
		}
		$fresh->order()->add_order_note(
			sprintf(
				/* translators: %d: renewal order number. */
				__( 'Renewal order #%d was saved but its payment was never asked for (the run stopped early). Asking now.', 'ashbi-subscriptions' ),
				$renewal->get_id()
			)
		);
		self::request_payment( $fresh, $renewal );
	}

	/**
	 * Whether payment for a renewal order has been asked for: charged (or tried), or invoiced.
	 *
	 * @param WC_Order $renewal Renewal order.
	 */
	public static function payment_requested( WC_Order $renewal ): bool {
		foreach ( array( self::PAY_REQUESTED, Retries::FIRST_FAILURE, \Ashbi\Subscriptions\Stripe\StripeGateway::OUR_INTENT ) as $key ) {
			if ( $renewal->meta_exists( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ask for a renewal's payment (charge the saved card, or email the invoice), exactly once per order.
	 * Safe to call from two runs at once: a lock and a mark on the order let only the first one through.
	 * Never asks when the order is no longer unpaid or the subscription is no longer billable.
	 *
	 * @param Subscription $sub     Subscription.
	 * @param WC_Order     $renewal Renewal order.
	 */
	public static function request_payment( Subscription $sub, WC_Order $renewal ): void {
		$key = 'pay-' . $renewal->get_id();
		if ( ! Mutex::acquire( $key ) ) {
			return; // Another request is asking for (or retrying) this payment right now.
		}
		try {
			$fresh = Subscription::fresh_order( $renewal->get_id() );
			// Another request may have cancelled the subscription (and with it this renewal) meanwhile: never ask for payment then.
			if ( null === $fresh || self::payment_requested( $fresh ) || ! self::may_charge( $fresh ) ) {
				return;
			}
			$fresh->update_meta_data( self::PAY_REQUESTED, gmdate( 'Y-m-d H:i:s' ) );
			$fresh->save();
			self::payer( $sub )->pay( $fresh, $sub );
		} catch ( \Throwable $e ) {
			self::log_failure( $sub, $e );
		} finally {
			Mutex::release( $key );
		}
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
	 * The first order has no subscription items left (the store edited them off). Nothing can be renewed until one
	 * is back. Say so once, not on every hourly check; the subscription keeps its status so the store decides.
	 *
	 * @param Subscription $sub Subscription.
	 */
	private static function note_no_lines( Subscription $sub ): void {
		$order = Subscription::fresh_order( $sub->id() );
		if ( null === $order || $order->meta_exists( self::NO_LINES_NOTED ) ) {
			return;
		}
		$order->update_meta_data( self::NO_LINES_NOTED, gmdate( 'Y-m-d H:i:s' ) );
		$order->save();
		$order->add_order_note( __( 'Renewals are on hold: this order has no subscription items left to renew (they were removed or changed). Nothing is billed until a subscription item is back on this order. To stop the subscription instead, cancel it in the Subscription box.', 'ashbi-subscriptions' ) );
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
