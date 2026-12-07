<?php
/**
 * The warning banner: live subscriptions will be invoiced (or renew late) because of a store-wide problem.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Admin;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\Runner;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Counts subscription by subscription, so it always agrees with the Payment row in the Subscription box.
 */
final class Notice {

	/**
	 * The last count: count, reason, the payment methods live subscriptions use, when it was made, and whether a
	 * subscription has changed since. Not autoloaded.
	 */
	public const OPTION = 'ashbsb_affected';

	/**
	 * Background job that counts again after subscriptions change, so admin pages never have to.
	 */
	public const RECOUNT = 'ashbsb_recount';

	private const MAX_AGE    = 600; // Count again after 10 minutes.
	private const HOURLY_AGE = 60;  // A "won't renew on time" warning is only trusted for a minute.

	/**
	 * Statuses that will be billed again: these are the "live" subscriptions.
	 */
	public const LIVE = array( Status::TRIAL, Status::ACTIVE, Status::PAUSED, Status::PAST_DUE );

	/**
	 * Wire the hooks. They run everywhere (cron, checkout, CLI); the banner prints in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'output' ) );
		add_action( self::RECOUNT, array( self::class, 'scan' ) );
		// Subscriptions change all the time (every renewal and checkout): count again in the background.
		add_action( Subscription::CHANGED, array( self::class, 'mark_stale' ) );
		// A setting or plugin change can fix (or cause) the problem: count again on the next page, so the banner is right.
		foreach ( array( 'woocommerce_update_options', 'update_option_woocommerce_stripe_settings', 'add_option_woocommerce_stripe_settings', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush' ) );
		}
	}

	/**
	 * Forget the count, so the next admin page counts again.
	 */
	public static function flush(): void {
		delete_option( self::OPTION );
	}

	/**
	 * A subscription changed: keep showing the last count, and count again in one background job.
	 */
	public static function mark_stale(): void {
		$last = get_option( self::OPTION );
		if ( is_array( $last ) && empty( $last['stale'] ) ) {
			$last['stale'] = true;
			update_option( self::OPTION, $last, false );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::RECOUNT, array(), \Ashbi\Subscriptions\Renewal\Schedule::GROUP ) ) {
			as_enqueue_async_action( self::RECOUNT, array(), \Ashbi\Subscriptions\Renewal\Schedule::GROUP );
		}
	}

	/**
	 * Count now and remember the result.
	 *
	 * @return array{count:int, reason:string, methods:string[], at:int, stale:bool}
	 */
	public static function scan(): array {
		$ids     = self::live_ids();
		$methods = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order ) {
				$methods[ (string) $order->get_payment_method() ] = true;
			}
		}
		$tally  = self::tally( $ids, Readiness::hourly_problem() );
		$result = array(
			'count'   => $tally['count'],
			'reason'  => $tally['reason'],
			'methods' => array_keys( $methods ),
			'at'      => time(),
			'stale'   => false,
		);
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/**
	 * The last count, counted again when missing or too old. A count marked stale by a subscription change is
	 * returned as it is when $accept_stale (the banner: its background recount is queued), else counted again.
	 *
	 * @param bool $accept_stale Whether a stale count will do.
	 * @return array{count:int, reason:string, methods:string[], at:int, stale:bool}
	 */
	public static function current( bool $accept_stale ): array {
		$last = get_option( self::OPTION );
		if ( ! is_array( $last ) || ! isset( $last['count'], $last['reason'], $last['methods'], $last['at'] ) || ! is_array( $last['methods'] ) ) {
			return self::scan();
		}
		$max = 'hourly_check' === $last['reason'] ? self::HOURLY_AGE : self::MAX_AGE;
		if ( time() - (int) $last['at'] > $max || ( ! empty( $last['stale'] ) && ! $accept_stale ) ) {
			return self::scan();
		}
		return array(
			'count'   => (int) $last['count'],
			'reason'  => (string) $last['reason'],
			'methods' => array_map( 'strval', $last['methods'] ),
			'at'      => (int) $last['at'],
			'stale'   => ! empty( $last['stale'] ),
		);
	}

	/**
	 * IDs of live subscriptions (their first orders).
	 *
	 * @return int[]
	 */
	public static function live_ids(): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		// One simple query per status, like the hourly sweep: it works the same with HPOS on and off.
		$ids = array();
		foreach ( self::LIVE as $status ) {
			$found = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'limit'      => -1,
					'return'     => 'ids',
					'meta_key'   => Subscription::STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WooCommerce order query, cached for 10 minutes.
					'meta_value' => $status, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WooCommerce order query, cached for 10 minutes.
				)
			);
			$ids = array_merge( $ids, array_map( 'intval', (array) $found ) );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * How many of these subscriptions are affected, and the most common reason.
	 *
	 * @param int[] $ids            Subscription IDs.
	 * @param bool  $hourly_problem Whether the hourly renewal check isn't running (then every live one is late).
	 * @return array{count:int, reason:string}
	 */
	public static function tally( array $ids, bool $hourly_problem ): array {
		$count   = 0;
		$reasons = array();
		foreach ( $ids as $id ) {
			$sub = Subscription::get( (int) $id );
			if ( null === $sub || ! in_array( $sub->status(), self::LIVE, true ) ) {
				continue;
			}
			if ( $hourly_problem ) {
				++$count;
				continue;
			}
			if ( Runner::payer( $sub ) instanceof AutoPayer ) {
				continue;
			}
			$reason = StripeGateway::renewal_reason( $sub );
			if ( in_array( $reason, Readiness::STORE_WIDE, true ) ) {
				++$count;
				$reasons[ $reason ] = ( $reasons[ $reason ] ?? 0 ) + 1;
			}
		}
		if ( $hourly_problem ) {
			return array(
				'count'  => $count,
				'reason' => $count > 0 ? 'hourly_check' : '',
			);
		}
		arsort( $reasons );
		return array(
			'count'  => $count,
			'reason' => (string) ( array_key_first( $reasons ) ?? '' ),
		);
	}

	/**
	 * The store's affected count for the banner.
	 *
	 * @return array{count:int, reason:string}
	 */
	public static function affected(): array {
		$last = self::current( true );
		return array(
			'count'  => $last['count'],
			'reason' => $last['reason'],
		);
	}

	/**
	 * Whether the banner belongs on this screen, for this user.
	 *
	 * @param mixed $screen Current screen (WP_Screen), or null.
	 */
	public static function should_show( $screen ): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! is_object( $screen ) || ! isset( $screen->id ) ) {
			return false;
		}
		$id = (string) $screen->id;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which screen this is.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'woocommerce_page_wc-settings' === $id && 'ashbsb' === $tab ) {
			return false; // The checklist is already on this page.
		}
		return 0 === strpos( $id, 'woocommerce_page_' ) || in_array( $id, array( 'dashboard', 'edit-shop_order', 'shop_order', 'product', 'edit-product' ), true );
	}

	/**
	 * The banner's HTML, or '' when nothing is affected. Every value is escaped here.
	 *
	 * @param array $affected Output of affected().
	 */
	public static function html( array $affected ): string {
		$count = (int) ( $affected['count'] ?? 0 );
		if ( $count <= 0 ) {
			return '';
		}
		$reason = (string) ( $affected['reason'] ?? '' );
		if ( 'hourly_check' === $reason ) {
			/* translators: %d: number of subscriptions. */
			$text = sprintf( _n( 'Ashbi Subscriptions: %d subscription won’t renew on time, because the hourly renewal check isn’t running.', 'Ashbi Subscriptions: %d subscriptions won’t renew on time, because the hourly renewal check isn’t running.', $count, 'ashbi-subscriptions' ), $count );
		} else {
			$because = array(
				'saved_cards'     => __( 'saved cards are off in the Stripe settings', 'ashbi-subscriptions' ),
				'stripe_plugin'   => __( 'the WooCommerce Stripe Gateway plugin isn’t active or is too old', 'ashbi-subscriptions' ),
				'gateway_missing' => __( 'the Stripe payment method they used is no longer available', 'ashbi-subscriptions' ),
			);
			$text    = sprintf(
				/* translators: 1: number of subscriptions, 2: the reason, such as "saved cards are off in the Stripe settings". */
				_n( 'Ashbi Subscriptions: %1$d subscription will be sent an invoice email instead of being charged, because %2$s.', 'Ashbi Subscriptions: %1$d subscriptions will be sent invoice emails instead of being charged, because %2$s.', $count, 'ashbi-subscriptions' ),
				$count,
				$because[ $reason ] ?? __( 'of a store setting', 'ashbi-subscriptions' )
			);
		}
		return '<div class="notice notice-warning ashbsb-notice"><p>' . esc_html( $text ) . ' <a href="' . esc_url( Readiness::settings_url() ) . '">' . esc_html__( 'See what to fix', 'ashbi-subscriptions' ) . '</a></p></div>';
	}

	/**
	 * Print the banner on admin screens where it belongs.
	 */
	public static function output(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( self::should_show( $screen ) ) {
			echo self::html( self::affected() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes every value.
		}
	}
}
