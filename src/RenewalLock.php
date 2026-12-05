<?php
/**
 * Create-once lock per subscription and billing date, so a renewal is never charged twice.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

use Ashbi\Subscriptions\Domain\Status;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Stores one row in the options table per parent order and billing date.
 *
 * Uses INSERT IGNORE on the unique option_name rather than add_option(), because add_option()
 * runs INSERT ... ON DUPLICATE KEY UPDATE and can report success to two racing processes.
 * Reads and writes go straight to the table so a persistent object cache can never hand out a stale answer.
 * Values are JSON: {"order_id":0,"at":"Y-m-d H:i:s"}.
 */
final class RenewalLock {

	private const PREFIX = '_ashbsb_lock_';

	/**
	 * Option holding the last lock row ID prune() looked at.
	 */
	public const PRUNE_CURSOR = 'ashbsb_lock_prune_cursor';

	/**
	 * A claim with no renewal order older than this (seconds) was abandoned by a crashed run.
	 */
	private const STALE_CLAIM = DAY_IN_SECONDS;

	/**
	 * Locks for billed dates before the next payment are kept this long (seconds) before they may go.
	 */
	private const KEEP_BILLED = 7 * DAY_IN_SECONDS;

	/**
	 * Option name for a parent order and billing date.
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date (any time zone).
	 */
	public static function name( int $parent_id, DateTimeImmutable $due ): string {
		return self::PREFIX . $parent_id . '_' . $due->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'YmdHis' );
	}

	/**
	 * Try to claim the billing date. Exactly one caller ever gets true.
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date.
	 */
	public static function take( int $parent_id, DateTimeImmutable $due ): bool {
		global $wpdb;
		$name  = self::name( $parent_id, $due );
		$value = self::encode( 0, gmdate( 'Y-m-d H:i:s' ) );
		$rows  = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock; caching would defeat it.
			$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $value )
		);
		self::forget_cache( $name );
		return 1 === (int) $rows;
	}

	/**
	 * Record which renewal order belongs to the claimed date. Does nothing when the date was never claimed.
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date.
	 * @param int               $order_id  Renewal order ID.
	 */
	public static function attach_order( int $parent_id, DateTimeImmutable $due, int $order_id ): void {
		global $wpdb;
		$name = self::name( $parent_id, $due );
		$row  = self::read( $name );
		if ( null === $row ) {
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
			$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", self::encode( $order_id, $row['at'] ), $name )
		);
		self::forget_cache( $name );
	}

	/**
	 * Renewal order attached to the date, or 0.
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date.
	 */
	public static function order_for( int $parent_id, DateTimeImmutable $due ): int {
		$row = self::read( self::name( $parent_id, $due ) );
		return null === $row ? 0 : $row['order_id'];
	}

	/**
	 * Whether the date has been claimed (a renewal for it is being made, or exists).
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date.
	 */
	public static function claimed( int $parent_id, DateTimeImmutable $due ): bool {
		return null !== self::read( self::name( $parent_id, $due ) );
	}

	/**
	 * Give the date back, but only if no renewal order was attached. A lock with an order is kept until prune()
	 * finds it can no longer matter.
	 *
	 * @param int               $parent_id Parent order ID.
	 * @param DateTimeImmutable $due       Billing date.
	 */
	public static function release( int $parent_id, DateTimeImmutable $due ): void {
		global $wpdb;
		$name = self::name( $parent_id, $due );
		// One statement, so a concurrent attach_order() cannot be lost between a read and a delete.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $name, $wpdb->esc_like( '{"order_id":0,' ) . '%' )
		);
		self::forget_cache( $name );
	}

	/**
	 * Remove lock rows that can no longer matter, a batch per call (a cursor moves through the table).
	 * A lock is removed only when:
	 * - it has no renewal order and was claimed over a day ago (a crashed run; it would block that date for good), or
	 * - its subscription is gone or has ended (nothing is billed again), or
	 * - its billing date is before the subscription's next payment and over a week old (dates only ever move
	 *   forward, and the store can't pick a past date, so it can't be billed again).
	 * A lock whose date is still the next payment is always kept: it is what stops a second renewal order
	 * when a run crashed before moving the date on. Each delete matches the exact value read, so a lock that
	 * changed meanwhile is left alone.
	 *
	 * @param DateTimeImmutable|null $now   Now.
	 * @param int                    $limit Rows to look at.
	 * @return int Rows removed.
	 */
	public static function prune( ?DateTimeImmutable $now = null, int $limit = 200 ): int {
		global $wpdb;
		$now     = ( $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$after   = max( 0, (int) get_option( self::PRUNE_CURSOR, 0 ) );
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock rows, hourly.
			$wpdb->prepare(
				"SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT %d",
				$wpdb->esc_like( self::PREFIX ) . '%',
				$after,
				max( 1, $limit )
			)
		);
		$rows    = is_array( $rows ) ? $rows : array();
		$removed = 0;
		$subs    = array();
		foreach ( $rows as $row ) {
			if ( ! preg_match( '/^' . preg_quote( self::PREFIX, '/' ) . '(\d+)_(\d{14})$/', (string) $row->option_name, $m ) ) {
				continue;
			}
			$due = DateTimeImmutable::createFromFormat( '!YmdHis', $m[2], new DateTimeZone( 'UTC' ) );
			$val = json_decode( (string) $row->option_value, true );
			if ( false === $due || ! is_array( $val ) ) {
				continue;
			}
			$parent = (int) $m[1];
			$order  = max( 0, (int) ( $val['order_id'] ?? 0 ) );
			if ( 0 === $order ) {
				$at    = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) ( $val['at'] ?? '' ), new DateTimeZone( 'UTC' ) );
				$prune = false !== $at && $at->getTimestamp() < $now->getTimestamp() - self::STALE_CLAIM;
			} else {
				if ( ! array_key_exists( $parent, $subs ) ) {
					$subs[ $parent ] = Subscription::get_fresh( $parent );
				}
				$sub   = $subs[ $parent ];
				$next  = null !== $sub ? $sub->next_payment() : null;
				$prune = null === $sub
					|| Status::is_ended( $sub->status() )
					|| ( null !== $next && $due < $next && $due->getTimestamp() < $now->getTimestamp() - self::KEEP_BILLED );
			}
			if ( $prune ) {
				$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
					$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", (string) $row->option_name, (string) $row->option_value )
				);
				self::forget_cache( (string) $row->option_name );
			}
		}
		$cursor = count( $rows ) >= max( 1, $limit ) ? (int) end( $rows )->option_id : 0;
		if ( $cursor !== $after ) {
			update_option( self::PRUNE_CURSOR, $cursor, false );
		}
		return $removed;
	}

	/**
	 * Read a lock row.
	 *
	 * @param string $name Option name.
	 * @return array{order_id:int,at:string}|null
	 */
	private static function read( string $name ): ?array {
		global $wpdb;
		$raw = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
		);
		if ( null === $raw ) {
			return null;
		}
		$data = json_decode( (string) $raw, true );
		return array(
			'order_id' => is_array( $data ) ? max( 0, (int) ( $data['order_id'] ?? 0 ) ) : 0,
			'at'       => is_array( $data ) ? (string) ( $data['at'] ?? '' ) : '',
		);
	}

	/**
	 * Encode a lock value. order_id comes first so release() can match it.
	 *
	 * @param int    $order_id Renewal order ID.
	 * @param string $at       When the lock was taken (UTC).
	 */
	private static function encode( int $order_id, string $at ): string {
		return (string) wp_json_encode(
			array(
				'order_id' => $order_id,
				'at'       => $at,
			)
		);
	}

	/**
	 * Drop any cached copy so get_option() and uninstall see the table.
	 *
	 * @param string $name Option name.
	 */
	private static function forget_cache( string $name ): void {
		wp_cache_delete( $name, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}
}
