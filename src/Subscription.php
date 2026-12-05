<?php
/**
 * A subscription, stored as meta on its first (parent) WooCommerce order.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Domain\Status;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps a parent WC_Order. All reads and writes go through order CRUD, so HPOS on and off behave the same.
 */
final class Subscription {

	public const STATUS      = '_ashbsb_status';
	public const FREQUENCY   = '_ashbsb_frequency';
	public const ANCHOR      = '_ashbsb_anchor_day';
	public const NEXT        = '_ashbsb_next_payment';
	public const TRIAL_END   = '_ashbsb_trial_end';
	public const PAUSE_UNTIL = '_ashbsb_pause_until';
	public const TERMS       = '_ashbsb_terms';
	public const TERMS_AT    = '_ashbsb_terms_accepted';
	public const PARENT      = '_ashbsb_parent_id';

	private const DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Fired with the subscription ID after its status or dates change, so its scheduled jobs can follow.
	 */
	public const CHANGED = 'ashbsb_subscription_changed';

	/**
	 * Use start() or get().
	 *
	 * @param WC_Order $order Parent order.
	 */
	private function __construct( private WC_Order $order ) {}

	/**
	 * Turn an order into a subscription.
	 *
	 * @param WC_Order               $order      Parent order (not yet a subscription).
	 * @param Frequency              $frequency  Billing frequency.
	 * @param int                    $anchor_day Day of month billing lands on (1-31).
	 * @param string                 $status     Starting status; must be valid and not ended.
	 * @param DateTimeImmutable|null $next       First renewal time, or null.
	 * @param string                 $terms      Plain-language terms the customer accepted.
	 * @param DateTimeImmutable|null $trial_end  When a free trial ends, or null.
	 * @throws InvalidArgumentException On bad input or when the order is already a subscription or renewal.
	 */
	public static function start( WC_Order $order, Frequency $frequency, int $anchor_day, string $status, ?DateTimeImmutable $next, string $terms, ?DateTimeImmutable $trial_end = null ): self {
		if ( ! Status::is_valid( $status ) || Status::is_ended( $status ) ) {
			throw new InvalidArgumentException( 'A subscription must start in an open status.' );
		}
		if ( $anchor_day < 1 || $anchor_day > 31 ) {
			throw new InvalidArgumentException( 'Anchor day must be 1-31.' );
		}
		// Check the saved order, not the caller's copy, which may be out of date.
		$saved = $order->get_id() ? self::fresh_order( $order->get_id() ) : null;
		if ( $saved instanceof WC_Order ) {
			$order = $saved;
		}
		if ( '' !== (string) $order->get_meta( self::STATUS ) || '' !== (string) $order->get_meta( self::PARENT ) ) {
			throw new InvalidArgumentException( 'This order is already part of a subscription.' );
		}

		$order->update_meta_data( self::STATUS, $status );
		$order->update_meta_data( self::FREQUENCY, $frequency->key() );
		$order->update_meta_data( self::ANCHOR, (string) $anchor_day );
		$order->update_meta_data( self::TERMS, $terms );
		$order->update_meta_data( self::TERMS_AT, gmdate( self::DATE_FORMAT ) );
		self::write_date( $order, self::NEXT, $next );
		self::write_date( $order, self::TRIAL_END, $trial_end );
		$order->save();

		/* translators: %s: the subscription terms the customer accepted. */
		$order->add_order_note( sprintf( __( 'Subscription started: %s', 'ashbi-subscriptions' ), $terms ) );
		do_action( self::CHANGED, (int) $order->get_id() );

		return new self( $order );
	}

	/**
	 * Load the subscription stored on an order.
	 *
	 * @param int $order_id Parent order ID.
	 * @return self|null Null when the order is missing, is a renewal, or is not a subscription.
	 */
	public static function get( int $order_id ): ?self {
		return self::wrap( $order_id > 0 ? wc_get_order( $order_id ) : false );
	}

	/**
	 * Like get(), but reads the order's meta straight from the database. Use it while holding a lock:
	 * a request can hold a copy loaded before another request wrote, and wc_get_order() returns that copy.
	 *
	 * @param int $order_id Parent order ID.
	 */
	public static function get_fresh( int $order_id ): ?self {
		return self::wrap( self::fresh_order( $order_id ) );
	}

	/**
	 * The order with its meta re-read from the database, or null.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function fresh_order( int $order_id ): ?WC_Order {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$order->read_meta_data( true );
		return $order;
	}

	/**
	 * Wrap an order when it holds a subscription.
	 *
	 * @param mixed $order Order or false.
	 */
	private static function wrap( $order ): ?self {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		if ( '' !== (string) $order->get_meta( self::PARENT ) || ! Status::is_valid( (string) $order->get_meta( self::STATUS ) ) ) {
			return null;
		}
		return new self( $order );
	}

	/**
	 * Billable subscriptions whose next payment is at or before $now, oldest first.
	 *
	 * @param DateTimeImmutable $now   Cut-off time.
	 * @param int               $limit Most to return.
	 * @return self[]
	 */
	public static function due( DateTimeImmutable $now, int $limit = 50 ): array {
		// meta_key/meta_value work in both order stores; meta_query is dropped by the old posts store.
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => -1,
				'return'       => 'ids',
				'meta_key'     => self::NEXT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query.
				'meta_value'   => $now->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATE_FORMAT ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query.
				'meta_compare' => '<=',
			)
		);

		$due = array();
		foreach ( (array) $ids as $id ) {
			$sub = self::get( (int) $id );
			// Re-check after loading: the query is a shortlist, the order is the truth.
			if ( $sub && Status::is_billable( $sub->status() ) && $sub->next_payment() && $sub->next_payment() <= $now ) {
				$due[] = $sub;
			}
		}
		usort(
			$due,
			static fn( self $a, self $b ): int => array( $a->next_payment(), $a->id() ) <=> array( $b->next_payment(), $b->id() )
		);
		return array_slice( $due, 0, max( 0, $limit ) );
	}

	/** Parent order. */
	public function order(): WC_Order {
		return $this->order;
	}

	/**
	 * Whether the first (parent) order was trashed, cancelled or refunded. Such a subscription is never billed:
	 * the hooks in Checkout\Starter cancel it, and the renewal runner and scheduler check this as a safety net.
	 */
	public function first_order_ended(): bool {
		return $this->order->has_status( array( 'trash', 'cancelled', 'refunded' ) );
	}

	/** Parent order ID, which is also the subscription ID. */
	public function id(): int {
		return (int) $this->order->get_id();
	}

	/** Current status. */
	public function status(): string {
		return (string) $this->order->get_meta( self::STATUS );
	}

	/** Billing frequency. */
	public function frequency(): Frequency {
		return Frequency::from_key( (string) $this->order->get_meta( self::FREQUENCY ) );
	}

	/** Day of month billing lands on. */
	public function anchor_day(): int {
		return (int) $this->order->get_meta( self::ANCHOR );
	}

	/** Next renewal time in UTC, or null. */
	public function next_payment(): ?DateTimeImmutable {
		return self::read_date( $this->order, self::NEXT );
	}

	/** Trial end in UTC, or null. */
	public function trial_end(): ?DateTimeImmutable {
		return self::read_date( $this->order, self::TRIAL_END );
	}

	/** Pause end in UTC, or null. */
	public function pause_until(): ?DateTimeImmutable {
		return self::read_date( $this->order, self::PAUSE_UNTIL );
	}

	/** The terms the customer accepted. Raw data: escape on output. */
	public function terms(): string {
		return (string) $this->order->get_meta( self::TERMS );
	}

	/**
	 * Change status if the rules allow it. Holds a per-subscription lock and reads the latest saved order,
	 * so neither a stale copy nor a request running at the same moment can undo a cancel.
	 *
	 * @param string $to   Wanted status.
	 * @param string $note Extra text for the order note.
	 * @return bool False when the move is not allowed or another request is busy with it; nothing changes.
	 */
	public function move_to( string $to, string $note = '' ): bool {
		// One change at a time per subscription, across requests, so a cancel cannot be overwritten.
		$key = 'sub-' . $this->id();
		if ( ! Mutex::acquire( $key ) ) {
			return false;
		}
		try {
			$fresh = self::fresh_order( $this->id() );
			if ( null === $fresh ) {
				return false;
			}
			$this->order = $fresh;
			$from        = $this->status();
			if ( ! Status::can_move( $from, $to ) ) {
				return false;
			}
			// Re-checked under the lock: a payment that just landed must not leave a paid subscription on hold.
			if ( Status::PAST_DUE === $to && 0 === $this->unpaid_renewal_id() ) {
				return false;
			}

			$fresh->update_meta_data( self::STATUS, $to );
			if ( Status::is_ended( $to ) ) {
				$fresh->delete_meta_data( self::NEXT ); // Nothing is ever billed again.
			}
			$fresh->save();

			/* translators: 1: old status, 2: new status (as shown to store owners, e.g. "Payment failed"). */
			$text = sprintf( __( 'Subscription %1$s → %2$s', 'ashbi-subscriptions' ), Admin\OrdersList::label( $from ), Admin\OrdersList::label( $to ) );
			$fresh->add_order_note( '' !== $note ? $text . ' — ' . $note : $text );
			do_action( self::CHANGED, $this->id() );
			do_action( 'ashbsb_status_changed', $this->id(), $from, $to );
			return true;
		} finally {
			Mutex::release( $key );
		}
	}

	/**
	 * A customer's subscriptions, newest first.
	 *
	 * @param int $user_id Customer user ID.
	 * @return self[]
	 */
	public static function for_customer( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'customer_id'  => $user_id,
				'limit'        => 100,
				'orderby'      => 'ID',
				'order'        => 'DESC',
				'meta_key'     => self::STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one customer's orders.
				'meta_compare' => 'EXISTS',
			)
		);
		$subs = array();
		foreach ( (array) $orders as $order ) {
			$sub = self::wrap( $order );
			if ( null !== $sub ) {
				$subs[] = $sub;
			}
		}
		return $subs;
	}

	/**
	 * Set or clear the next renewal time.
	 *
	 * @param DateTimeImmutable|null $when Time, or null to clear.
	 */
	public function set_next_payment( ?DateTimeImmutable $when ): void {
		self::write_date( $this->order, self::NEXT, $when );
		$this->order->save();
		do_action( self::CHANGED, $this->id() );
	}

	/**
	 * Change the day of month that monthly and yearly renewals land on.
	 *
	 * @param int $day 1-31.
	 * @throws InvalidArgumentException When outside 1-31.
	 */
	public function set_anchor_day( int $day ): void {
		if ( $day < 1 || $day > 31 ) {
			throw new InvalidArgumentException( 'Anchor day must be 1-31.' );
		}
		$this->order->update_meta_data( self::ANCHOR, (string) $day );
		$this->order->save();
	}

	/**
	 * Set or clear when a pause ends.
	 *
	 * @param DateTimeImmutable|null $when Time, or null to clear.
	 */
	public function set_pause_until( ?DateTimeImmutable $when ): void {
		self::write_date( $this->order, self::PAUSE_UNTIL, $when );
		$this->order->save();
		do_action( self::CHANGED, $this->id() );
	}

	/**
	 * The newest renewal order still waiting for payment (pending, failed or on hold), or 0.
	 */
	public function unpaid_renewal_id(): int {
		foreach ( $this->renewal_ids() as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Renewal order IDs for this subscription, newest first.
	 *
	 * @return int[]
	 */
	public function renewal_ids(): array {
		$ids = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => -1,
				'return'     => 'ids',
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'meta_key'   => self::PARENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query.
				'meta_value' => (string) $this->id(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query.
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Store a date as UTC text, or remove it.
	 *
	 * @param WC_Order               $order Order.
	 * @param string                 $key   Meta key.
	 * @param DateTimeImmutable|null $when  Time or null.
	 */
	private static function write_date( WC_Order $order, string $key, ?DateTimeImmutable $when ): void {
		if ( null === $when ) {
			$order->delete_meta_data( $key );
			return;
		}
		$order->update_meta_data( $key, $when->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATE_FORMAT ) );
	}

	/**
	 * Read a stored UTC date.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 */
	private static function read_date( WC_Order $order, string $key ): ?DateTimeImmutable {
		$value = (string) $order->get_meta( $key );
		if ( '' === $value ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!' . self::DATE_FORMAT, $value, new DateTimeZone( 'UTC' ) );
		return false === $date ? null : $date;
	}
}
