<?php
/**
 * "Ready to renew": local checks that renewals will charge cards, shown on the Subscriptions settings tab.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Admin;

use Ashbi\Subscriptions\Product\Plan;
use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Every check reads this site's own settings and data. Nothing is sent anywhere.
 */
final class Readiness {

	/**
	 * Reasons that come from a store setting (not from how one customer paid): these count towards the warning banner.
	 */
	public const STORE_WIDE = array( 'stripe_plugin', 'gateway_missing', 'saved_cards' );

	/**
	 * How late a scheduled job may be before the hourly check counts as not running, unless the store says otherwise:
	 * one day, like Action Scheduler's own past-due warning (a literal, so unit tests need no WordPress). Quiet stores
	 * only run background tasks when someone visits, so a few hours late overnight is normal.
	 */
	private const LATE = 86400;

	/**
	 * Turn facts about the store into a state for each check: ok, problem or info. No WordPress calls here.
	 *
	 * @param array $facts See facts().
	 * @return array<string,string> Check ID => state, in display order.
	 */
	public static function evaluate( array $facts ): array {
		$plugin_ok   = ! empty( $facts['plugin_ok'] );
		$present     = ! empty( $facts['stripe_present'] );
		$manual_only = ! $present && empty( $facts['stripe_subs'] );
		$states      = array();

		if ( $manual_only ) {
			$states['stripe_plugin'] = 'info';
		} else {
			$states['stripe_plugin']  = $plugin_ok ? 'ok' : 'problem';
			$states['stripe_enabled'] = $plugin_ok && ! empty( $facts['can_renew'] ) ? 'ok' : 'problem';
			$states['saved_cards']     = $plugin_ok && empty( $facts['saved_cards_problem'] ) ? 'ok' : 'problem';
			$states['payment_methods'] = $plugin_ok && empty( $facts['missing_methods'] ) ? 'ok' : 'problem';
		}

		$overdue                = isset( $facts['oldest_overdue'] ) ? (int) $facts['oldest_overdue'] : null;
		$now                    = isset( $facts['now'] ) ? (int) $facts['now'] : 0;
		$late_after             = isset( $facts['late_after'] ) && (int) $facts['late_after'] > 0 ? (int) $facts['late_after'] : self::LATE;
		$late                   = null !== $overdue && $now - $overdue > $late_after;
		$states['hourly_check'] = ! empty( $facts['sweep_scheduled'] ) && ! $late ? 'ok' : 'problem';
		$states['products']     = ! empty( $facts['has_products'] ) ? 'ok' : 'problem';

		if ( $present ) {
			$states['stripe_mode'] = 'info';
		}
		return $states;
	}

	/**
	 * Facts about the hourly renewal check.
	 *
	 * @param int|null $now The moment to judge at (default now).
	 * @return array{sweep_scheduled:bool, oldest_overdue:?int, now:int, late_after:int}
	 */
	public static function sweep_facts( ?int $now = null ): array {
		$now        = $now ?? time();
		$late_after = (int) apply_filters( 'action_scheduler_pastdue_actions_seconds', DAY_IN_SECONDS );
		$late_after = $late_after > 0 ? $late_after : self::LATE;
		$overdue    = null;
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$late = as_get_scheduled_actions(
				array(
					'group'        => Schedule::GROUP,
					'status'       => 'pending',
					'date'         => gmdate( 'Y-m-d H:i:s', $now - $late_after - 1 ),
					'date_compare' => '<=',
					'per_page'     => 1,
					'orderby'      => 'date',
					'order'        => 'ASC',
				)
			);
			foreach ( (array) $late as $action ) {
				$date = is_object( $action ) && method_exists( $action, 'get_schedule' ) ? $action->get_schedule()->get_date() : null;
				if ( $date instanceof \DateTimeInterface ) {
					$overdue = $date->getTimestamp();
				}
			}
		}
		return array(
			'sweep_scheduled' => function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( Schedule::SWEEP, array(), Schedule::GROUP ),
			'oldest_overdue'  => $overdue,
			'now'             => $now,
			'late_after'      => $late_after,
		);
	}

	/**
	 * Whether the hourly renewal check isn't running.
	 */
	public static function hourly_problem(): bool {
		return 'problem' === self::evaluate( self::sweep_facts() )['hourly_check'];
	}

	/**
	 * Gather the facts from this site.
	 */
	public static function facts(): array {
		// The payment methods live subscriptions use, from the banner's count (counted again here if out of date).
		$methods     = Notice::current( false )['methods'];
		$stripe_subs = array() !== array_filter( $methods, array( StripeGateway::class, 'is_stripe' ) );
		$products    = function_exists( 'wc_get_products' ) ? wc_get_products(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => 'publish',
				'meta_key'   => Plan::ENABLED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, settings page only.
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one row, settings page only.
			)
		) : array();

		return array_merge(
			array(
				'plugin_ok'           => StripeGateway::plugin_ok(),
				'stripe_present'      => defined( 'WC_STRIPE_VERSION' ),
				'stripe_subs'         => $stripe_subs,
				'can_renew'           => StripeGateway::can_renew(),
				'saved_cards_problem' => StripeGateway::saved_cards_problem( $methods ),
				'missing_methods'     => StripeGateway::missing_methods( $methods ),
				'has_products'        => array() !== (array) $products,
				'test_mode'           => StripeGateway::test_mode(),
			),
			self::sweep_facts()
		);
	}

	/**
	 * The checklist: each line with its state, a plain sentence and, for problems, where to fix it.
	 *
	 * @return array<int,array{id:string,state:string,label:string,fix_url:string}>
	 */
	public static function checks(): array {
		$facts  = self::facts();
		$stripe  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe' );
		$install = current_user_can( 'install_plugins' ) ? admin_url( 'plugin-install.php?tab=search&type=term&s=woocommerce-gateway-stripe' ) : admin_url( 'plugins.php' );
		$out    = array();
		foreach ( self::evaluate( $facts ) as $id => $state ) {
			$label = '';
			$url   = '';
			switch ( $id ) {
				case 'stripe_plugin':
					if ( 'info' === $state ) {
						$label = __( 'Automatic card renewals need the WooCommerce Stripe Gateway plugin. Without it, every renewal is sent as an invoice email.', 'ashbi-subscriptions' );
						$url   = $install;
					} elseif ( 'ok' === $state ) {
						$label = __( 'The WooCommerce Stripe Gateway plugin is active and up to date.', 'ashbi-subscriptions' );
					} elseif ( $facts['stripe_present'] ) {
						$label = __( 'Update WooCommerce Stripe Gateway to 10.0 or newer. Until then, renewals are sent as invoice emails.', 'ashbi-subscriptions' );
						$url   = admin_url( 'plugins.php' );
					} else {
						$label = __( 'Install and activate WooCommerce Stripe Gateway 10.0 or newer. Until then, renewals are sent as invoice emails.', 'ashbi-subscriptions' );
						$url   = $install;
					}
					break;
				case 'stripe_enabled':
					if ( 'ok' === $state ) {
						$label = __( 'Stripe card payments are on, so customers can subscribe with a card.', 'ashbi-subscriptions' );
					} else {
						$label = $facts['plugin_ok'] ? __( 'Turn on Stripe card payments, so new customers can subscribe with a card. (Existing card subscriptions keep renewing.)', 'ashbi-subscriptions' ) : __( 'Needs the Stripe plugin first.', 'ashbi-subscriptions' );
						$url   = $facts['plugin_ok'] ? $stripe : admin_url( 'plugins.php' );
					}
					break;
				case 'saved_cards':
					if ( 'ok' === $state ) {
						$label = __( 'Saved cards are on, so cards can be charged at renewal.', 'ashbi-subscriptions' );
					} else {
						$label = $facts['plugin_ok'] ? __( 'Turn on Saved cards in the Stripe settings. Without it no card is kept, so renewals are invoiced.', 'ashbi-subscriptions' ) : __( 'Needs the Stripe plugin first.', 'ashbi-subscriptions' );
						$url   = $facts['plugin_ok'] ? $stripe : admin_url( 'plugins.php' );
					}
					break;
				case 'payment_methods':
					if ( 'ok' === $state ) {
						$label = __( 'Every Stripe payment method your subscriptions use is available.', 'ashbi-subscriptions' );
					} elseif ( ! $facts['plugin_ok'] ) {
						$label = __( 'Needs the Stripe plugin first.', 'ashbi-subscriptions' );
						$url   = admin_url( 'plugins.php' );
					} else {
						$label = sprintf(
							/* translators: %s: payment method IDs, such as "stripe_sepa". */
							__( 'Some subscriptions were paid with a Stripe payment method that is no longer available (%s), so they renew by invoice. Turn it back on in the Stripe settings.', 'ashbi-subscriptions' ),
							implode( ', ', $facts['missing_methods'] )
						);
						$url = $stripe;
					}
					break;
				case 'hourly_check':
					if ( 'ok' === $state ) {
						$label = __( 'The hourly renewal check is running.', 'ashbi-subscriptions' );
					} else {
						$label = __( 'The hourly renewal check isn’t running. WordPress background tasks may be off (WP-Cron).', 'ashbi-subscriptions' );
						$url   = admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=ashbsb&status=pending' );
					}
					break;
				case 'products':
					if ( 'ok' === $state ) {
						$label = __( 'At least one product offers Subscribe and save.', 'ashbi-subscriptions' );
					} else {
						$label = __( 'No product offers Subscribe and save yet. Turn it on in a product’s Subscription tab.', 'ashbi-subscriptions' );
						$url   = admin_url( 'edit.php?post_type=product' );
					}
					break;
				case 'stripe_mode':
					if ( true === $facts['test_mode'] ) {
						$label = __( 'Stripe is in test mode: no real cards are charged.', 'ashbi-subscriptions' );
					} elseif ( false === $facts['test_mode'] ) {
						$label = __( 'Stripe is in live mode.', 'ashbi-subscriptions' );
					} else {
						$label = __( 'Stripe’s test or live mode isn’t set yet.', 'ashbi-subscriptions' );
					}
					$url = $stripe;
					break;
			}
			$out[] = array(
				'id'      => (string) $id,
				'state'   => $state,
				'label'   => $label,
				'fix_url' => $url,
			);
		}
		return $out;
	}

	/**
	 * The Subscriptions settings tab.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=ashbsb' );
	}

	/**
	 * Why a subscription renews by invoice, in a plain sentence.
	 *
	 * @param string   $code  A renewal_reason() code.
	 * @param WC_Order $order The subscription's first order.
	 */
	public static function reason_text( string $code, WC_Order $order ): string {
		switch ( $code ) {
			case 'not_stripe':
				$title = trim( wp_strip_all_tags( (string) $order->get_payment_method_title() ) ) !== '' ? (string) $order->get_payment_method_title() : __( 'a manual payment method', 'ashbi-subscriptions' );
				/* translators: %s: payment method name, such as "Cheque". */
				return sprintf( __( 'Paid with %s, which renews by invoice.', 'ashbi-subscriptions' ), $title );
			case 'one_off':
				return __( 'Paid with a method that can’t be charged again (such as Klarna or Afterpay).', 'ashbi-subscriptions' );
			case 'stripe_plugin':
				return __( 'The WooCommerce Stripe Gateway plugin (10.0 or newer) isn’t active.', 'ashbi-subscriptions' );
			case 'gateway_missing':
				return __( 'The Stripe payment method this subscription used is no longer available.', 'ashbi-subscriptions' );
			case 'saved_cards':
				return __( 'Saved cards are off in the Stripe settings, so no card is kept.', 'ashbi-subscriptions' );
			default:
				return __( 'Another plugin chose invoice payments.', 'ashbi-subscriptions' );
		}
	}

	/**
	 * The checklist's HTML. Every value is escaped here.
	 */
	public static function render(): string {
		$words = array(
			'ok'      => array( __( 'Ready', 'ashbi-subscriptions' ), 'yes-alt', '#00a32a' ),
			'problem' => array( __( 'Needs attention', 'ashbi-subscriptions' ), 'warning', '#d63638' ),
			'info'    => array( __( 'Info', 'ashbi-subscriptions' ), 'info-outline', '#2457ff' ),
		);
		$out  = '<div class="ashbsb-ready">';
		$out .= '<h2>' . esc_html__( 'Ready to renew', 'ashbi-subscriptions' ) . '</h2>';
		$out .= '<p>' . esc_html__( 'These checks run on your own site. Nothing is sent anywhere.', 'ashbi-subscriptions' ) . '</p>';
		$out .= '<ul class="ashbsb-ready__list">';
		foreach ( self::checks() as $check ) {
			$word = $words[ $check['state'] ] ?? $words['info'];
			$out .= '<li data-check="' . esc_attr( $check['id'] ) . '" data-state="' . esc_attr( $check['state'] ) . '" style="margin:0 0 8px">';
			$out .= '<span class="dashicons dashicons-' . esc_attr( $word[1] ) . '" style="color:' . esc_attr( $word[2] ) . '" aria-hidden="true"></span> ';
			$out .= '<strong>' . esc_html( $word[0] ) . ':</strong> ' . esc_html( $check['label'] );
			if ( '' !== $check['fix_url'] ) {
				$link = 'problem' === $check['state'] ? __( 'Fix it', 'ashbi-subscriptions' ) : __( 'Open', 'ashbi-subscriptions' );
				$out .= ' <a href="' . esc_url( $check['fix_url'] ) . '">' . esc_html( $link ) . '</a>';
			}
			$out .= '</li>';
		}
		$out .= '</ul></div>';
		return $out;
	}
}
