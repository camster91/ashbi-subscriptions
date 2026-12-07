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

	public const CACHE = 'ashbsb_affected';

	/**
	 * Statuses that will be billed again: these are the "live" subscriptions.
	 */
	public const LIVE = array( Status::TRIAL, Status::ACTIVE, Status::PAUSED, Status::PAST_DUE );

	/**
	 * Wire the hooks. The cache is cleared everywhere (cron, checkout, CLI); the banner prints in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'output' ) );
		add_action( Subscription::CHANGED, array( self::class, 'flush' ) );
		add_action( 'woocommerce_update_options', array( self::class, 'flush' ) );
		add_action( 'activated_plugin', array( self::class, 'flush' ) );
		add_action( 'deactivated_plugin', array( self::class, 'flush' ) );
	}

	/**
	 * Forget the cached count.
	 */
	public static function flush(): void {
		delete_transient( self::CACHE );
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
	 * The store's affected count, cached for 10 minutes.
	 *
	 * @return array{count:int, reason:string}
	 */
	public static function affected(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && isset( $cached['count'], $cached['reason'] ) ) {
			return array(
				'count'  => (int) $cached['count'],
				'reason' => (string) $cached['reason'],
			);
		}
		$result = self::tally( self::live_ids(), Readiness::hourly_problem() );
		set_transient( self::CACHE, $result, 10 * MINUTE_IN_SECONDS );
		return $result;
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
