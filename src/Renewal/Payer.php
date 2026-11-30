<?php
/**
 * How a renewal order gets paid.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Subscription;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * A payment method for renewal orders.
 */
interface Payer {

	/**
	 * Collect payment for a renewal order that has just been created (status pending).
	 *
	 * @param WC_Order     $renewal Renewal order.
	 * @param Subscription $sub     Its subscription.
	 */
	public function pay( WC_Order $renewal, Subscription $sub ): void;
}
