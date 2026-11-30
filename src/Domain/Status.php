<?php
/**
 * Subscription statuses and the moves allowed between them.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Status rules. Cancelled and expired are final.
 */
final class Status {

	public const TRIAL          = 'trial';
	public const ACTIVE         = 'active';
	public const PAUSED         = 'paused';
	public const PAST_DUE       = 'past_due';
	public const PENDING_CANCEL = 'pending_cancel';
	public const CANCELLED      = 'cancelled';
	public const EXPIRED        = 'expired';

	private const MOVES = array(
		self::TRIAL          => array( self::ACTIVE, self::PENDING_CANCEL, self::CANCELLED ),
		self::ACTIVE         => array( self::PAUSED, self::PAST_DUE, self::PENDING_CANCEL, self::CANCELLED, self::EXPIRED ),
		self::PAUSED         => array( self::ACTIVE, self::PENDING_CANCEL, self::CANCELLED ),
		self::PAST_DUE       => array( self::ACTIVE, self::PENDING_CANCEL, self::CANCELLED ),
		self::PENDING_CANCEL => array( self::ACTIVE, self::TRIAL, self::PAUSED, self::PAST_DUE, self::CANCELLED ), // Undo a cancel back to where it was.
		self::CANCELLED      => array(),
		self::EXPIRED        => array(),
	);

	/**
	 * Every status, in lifecycle order.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::MOVES );
	}

	/**
	 * Whether a string is a known status (exact, lower case).
	 *
	 * @param string $status Status.
	 */
	public static function is_valid( string $status ): bool {
		return isset( self::MOVES[ $status ] );
	}

	/**
	 * Whether a subscription may move from one status to another.
	 *
	 * @param string $from Current status.
	 * @param string $to   Wanted status.
	 */
	public static function can_move( string $from, string $to ): bool {
		return self::is_valid( $from ) && in_array( $to, self::MOVES[ $from ], true );
	}

	/**
	 * Whether renewals should be charged in this status. Past due is not: nothing more is charged until paid.
	 *
	 * @param string $status Status.
	 */
	public static function is_billable( string $status ): bool {
		return in_array( $status, array( self::TRIAL, self::ACTIVE ), true );
	}

	/**
	 * Whether the subscription is over for good.
	 *
	 * @param string $status Status.
	 */
	public static function is_ended( string $status ): bool {
		return in_array( $status, array( self::CANCELLED, self::EXPIRED ), true );
	}
}
