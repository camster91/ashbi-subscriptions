<?php
/**
 * Turns a paid order with a subscription line into the subscription, exactly once.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Checkout;

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Mutex;
use Ashbi\Subscriptions\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for paid orders and starts their subscription from what was agreed at checkout.
 */
final class Starter {

	private const NOT_STARTED = '_ashbsb_not_started';

	/**
	 * Wire the hooks. Several can fire for one payment; maybe_start() is safe to call repeatedly.
	 */
	public static function register(): void {
		add_action( 'woocommerce_payment_complete', array( self::class, 'on_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'on_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_paid' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'show_terms' ) );
	}

	/**
	 * Hook callback.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_paid( $order_id ): void {
		self::maybe_start( (int) $order_id );
	}

	/**
	 * Start the subscription for a paid order, or return the one already started.
	 *
	 * @param int                    $order_id Order ID.
	 * @param DateTimeImmutable|null $now      Paid time (defaults to now).
	 * @return Subscription|null Null when the order isn't (or can't become) a subscription.
	 */
	public static function maybe_start( int $order_id, ?DateTimeImmutable $now = null ): ?Subscription {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( Subscription::PARENT ) || null === OrderCapture::frequency_of( $order ) ) {
			return null;
		}
		$existing = Subscription::get( $order_id );
		if ( null !== $existing || ! $order->is_paid() ) {
			return $existing;
		}

		$key = 'start-' . $order_id;
		if ( ! Mutex::acquire( $key ) ) {
			return null; // Another request is starting it right now.
		}
		try {
			$order    = wc_get_order( $order_id );
			$existing = Subscription::get( $order_id );
			if ( null !== $existing || ! $order instanceof WC_Order ) {
				return $existing;
			}
			if ( $order->get_customer_id() <= 0 ) {
				if ( 'no_account' !== $order->get_meta( self::NOT_STARTED ) ) {
					$order->update_meta_data( self::NOT_STARTED, 'no_account' );
					$order->save();
					$order->add_order_note( __( 'Not started as a subscription: the order has no customer account.', 'ashbi-subscriptions' ) );
				}
				return null;
			}
			return self::start( $order, $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		} finally {
			Mutex::release( $key );
		}
	}

	/**
	 * Start from the frequency, trial and terms saved at checkout.
	 *
	 * @param WC_Order          $order Paid order with a customer.
	 * @param DateTimeImmutable $now   Paid time.
	 */
	private static function start( WC_Order $order, DateTimeImmutable $now ): Subscription {
		$now       = $now->setTimezone( new DateTimeZone( 'UTC' ) );
		$frequency = Frequency::from_key( (string) OrderCapture::frequency_of( $order ) );
		$anchor    = (int) $now->format( 'j' );
		$trial     = max( 0, (int) $order->get_meta( OrderCapture::TRIAL ) );
		$terms     = (string) $order->get_meta( OrderCapture::TERMS );

		if ( $trial > 0 ) {
			$trial_end = $now->modify( '+' . $trial . ' days' );
			return Subscription::start( $order, $frequency, $anchor, Status::TRIAL, $trial_end, $terms, $trial_end );
		}
		return Subscription::start( $order, $frequency, $anchor, Status::ACTIVE, $frequency->next( $now, $anchor ), $terms );
	}

	/**
	 * Terms on the order-received page and in My Account's order view.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function show_terms( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$sub = Subscription::get( $order->get_id() );
		if ( null !== $sub && '' !== $sub->terms() ) {
			printf( '<p class="ashbsb-terms"><strong>%1$s</strong> %2$s</p>', esc_html__( 'Subscription:', 'ashbi-subscriptions' ), esc_html( $sub->terms() ) );
		}
	}
}
