<?php
/**
 * Charges a renewal order automatically.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Stripe;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * One automatic charge attempt.
 */
interface Charger {

	public const PAID          = 'paid';
	public const FAILED        = 'failed';
	public const ACTION_NEEDED = 'action_needed';
	public const PENDING       = 'pending';
	public const BUSY          = 'busy'; // The customer is paying this order themselves right now: no charge was tried.
	public const SKIPPED       = 'skipped'; // The renewal is no longer unpaid, or its subscription ended: no charge was tried.

	/**
	 * Try to charge the renewal order now.
	 *
	 * @param WC_Order $renewal Renewal order.
	 * @return string One of the constants above.
	 */
	public function charge( WC_Order $renewal ): string;
}
