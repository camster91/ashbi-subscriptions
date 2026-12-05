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
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_first_order_ended' ) );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_first_order_ended' ) );
		add_action( 'woocommerce_trash_order', array( self::class, 'on_first_order_trashed' ) ); // HPOS (and WooCommerce's own trash with posts storage).
		add_action( 'wp_trash_post', array( self::class, 'on_first_order_trashed' ) ); // Posts storage: the classic orders screen trashes the post directly.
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
			// Read from the database: another request may have started it since this one loaded the order.
			$order    = Subscription::fresh_order( $order_id );
			$existing = Subscription::get_fresh( $order_id );
			if ( null !== $existing || null === $order ) {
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
		} catch ( \Throwable $e ) {
			// Never break the payment response: the shopper has already paid. Tell the owner instead.
			try {
				$note = wc_get_order( $order_id );
				if ( $note instanceof WC_Order ) {
					$note->add_order_note( __( 'The subscription could not be started. Check this order and start it again by changing its status.', 'ashbi-subscriptions' ) );
				}
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the log below still records it.
			}
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Subscription start failed for order ' . $order_id . ': ' . $e->getMessage(), array( 'source' => 'ashbi-subscriptions' ) );
			}
			return null;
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
		$trial     = max( 0, (int) $order->get_meta( OrderCapture::TRIAL ) );
		$terms     = (string) $order->get_meta( OrderCapture::TERMS );

		$store = Frequency::store_zone(); // The billing day is a day in the store's calendar, not UTC's.
		if ( $trial > 0 ) {
			// The first charge is at the trial end, so the schedule follows that day.
			$trial_end = $now->setTimezone( $store )->modify( '+' . $trial . ' days' )->setTimezone( new DateTimeZone( 'UTC' ) );
			return Subscription::start( $order, $frequency, (int) $trial_end->setTimezone( $store )->format( 'j' ), Status::TRIAL, $trial_end, $terms, $trial_end );
		}
		$anchor = (int) $now->setTimezone( $store )->format( 'j' );
		return Subscription::start( $order, $frequency, $anchor, Status::ACTIVE, $frequency->next( $now, $anchor ), $terms );
	}

	/**
	 * The first order was cancelled or refunded: end its subscription so it is never charged again.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_first_order_ended( $order_id ): void {
		$sub = Subscription::get_fresh( (int) $order_id );
		if ( null !== $sub && ! Status::is_ended( $sub->status() ) ) {
			$sub->move_to( Status::CANCELLED, __( 'the first order was cancelled or refunded', 'ashbi-subscriptions' ) );
		}
	}

	/**
	 * The first order was moved to the trash: cancel its subscription (which also removes its scheduled jobs and
	 * cancels any unpaid renewal). Restoring the order from the trash does not restart it: cancelled is final.
	 *
	 * @param int $order_id Order (or post) ID.
	 */
	public static function on_first_order_trashed( $order_id ): void {
		$order_id = (int) $order_id;
		if ( 'wp_trash_post' === current_filter() && ! in_array( get_post_type( $order_id ), array( 'shop_order', 'shop_order_placehold' ), true ) ) {
			return;
		}
		$sub = Subscription::get_fresh( $order_id );
		if ( null === $sub || Status::is_ended( $sub->status() ) ) {
			return;
		}
		if ( ! $sub->move_to( Status::CANCELLED, __( 'the first order was moved to the trash', 'ashbi-subscriptions' ) ) ) {
			// Busy right now: the renewal job sees the trashed order and cancels then; make sure it runs soon.
			\Ashbi\Subscriptions\Renewal\Schedule::sync( $order_id );
		}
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
