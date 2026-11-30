<?php
/**
 * Reacts to renewal orders being paid.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * A paid renewal stops its retries; a past-due subscription comes back to active with a future next date.
 */
final class PaymentEvents {

	/**
	 * Wire the hooks. Several can fire for one payment; renewal_paid() is safe to repeat.
	 */
	public static function register(): void {
		add_action( 'woocommerce_payment_complete', array( self::class, 'renewal_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'renewal_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'renewal_paid' ) );
	}

	/**
	 * A renewal order was paid.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function renewal_paid( $order_id ): void {
		$renewal = wc_get_order( (int) $order_id );
		if ( ! $renewal instanceof WC_Order || ! $renewal->is_paid() ) {
			return;
		}
		$parent_id = (int) $renewal->get_meta( Subscription::PARENT );
		if ( $parent_id <= 0 ) {
			return;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'ashbsb_retry', array( $renewal->get_id() ), Schedule::GROUP );
		}

		self::reactivate(
			$parent_id,
			sprintf(
				/* translators: %d: renewal order number. */
				__( 'renewal order #%d was paid', 'ashbi-subscriptions' ),
				$renewal->get_id()
			)
		);
	}

	/**
	 * Bring a past-due subscription with nothing unpaid back to active, moving a missed date forward first
	 * (so reactivating never queues a job for the past). No catch-up charge. Safe to repeat.
	 *
	 * @param int    $sub_id Subscription ID.
	 * @param string $note   Note for the status change.
	 */
	public static function reactivate( int $sub_id, string $note ): bool {
		$sub = Subscription::get_fresh( $sub_id );
		if ( null === $sub || Status::PAST_DUE !== $sub->status() || $sub->unpaid_renewal_id() > 0 ) {
			return false;
		}
		$now  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$next = $sub->next_payment();
		if ( null === $next || $next <= $now ) {
			Runner::advance( $sub, $next ?? $now, $now );
		}
		return (bool) Subscription::get_fresh( $sub_id )?->move_to( Status::ACTIVE, $note );
	}
}
