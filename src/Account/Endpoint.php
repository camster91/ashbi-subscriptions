<?php
/**
 * The "Subscriptions" page under My Account.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Account;

use Ashbi\Subscriptions\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the customer's subscriptions; with an ID, shows one with its actions. Templates are overridable
 * by copying them to yourtheme/woocommerce/myaccount/.
 */
final class Endpoint {

	public const SLUG  = 'ashbsb-subscriptions'; // Prefixed: other subscription plugins use 'subscriptions'. The menu label stays "Subscriptions".
	public const FLUSH = 'ashbsb_flush_rewrite';

	/**
	 * Plugin version for which a missing rewrite rule was last repaired on this site.
	 */
	public const RULES_CHECKED = 'ashbsb_rules_checked';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ) );
		add_filter( 'woocommerce_endpoint_' . self::SLUG . '_title', array( self::class, 'title' ) );
		add_action( 'woocommerce_account_' . self::SLUG . '_endpoint', array( self::class, 'render' ) );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the endpoint to WooCommerce's account endpoints.
	 *
	 * @param array<string, string> $vars Query vars.
	 * @return array<string, string>
	 */
	public static function query_vars( $vars ): array {
		$vars                = is_array( $vars ) ? $vars : array();
		$vars[ self::SLUG ] = self::SLUG;
		return $vars;
	}

	/**
	 * Add the menu item after Orders.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public static function menu( $items ): array {
		$items = is_array( $items ) ? $items : array();
		$out   = array();
		foreach ( $items as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'orders' === $key ) {
				$out[ self::SLUG ] = __( 'Subscriptions', 'ashbi-subscriptions' );
			}
		}
		if ( ! isset( $out[ self::SLUG ] ) ) {
			$out = array_slice( $out, 0, 1, true ) + array( self::SLUG => __( 'Subscriptions', 'ashbi-subscriptions' ) ) + array_slice( $out, 1, null, true );
		}
		return $out;
	}

	/**
	 * Page title.
	 */
	public static function title(): string {
		return __( 'Subscriptions', 'ashbi-subscriptions' );
	}

	/**
	 * Page content.
	 *
	 * @param string $value Endpoint value: '' for the list, or a subscription ID.
	 */
	public static function render( $value = '' ): void {
		echo '<div class="ashbsb-ui ashbsb-account"' . \Ashbi\Subscriptions\Looks::attributes() . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes() escapes.
		self::render_inner( is_scalar( $value ) ? (string) $value : '' );
		echo '</div>';
	}

	/**
	 * The page content inside the kit wrapper.
	 *
	 * @param string $value Endpoint value.
	 */
	private static function render_inner( string $value ): void {
		$user  = get_current_user_id();
		if ( '' === $value ) {
			wc_get_template( 'myaccount/ashbsb-subscriptions.php', array( 'subscriptions' => Subscription::for_customer( $user ) ), '', ASHBSB_DIR . 'templates/' );
			return;
		}
		$sub = ctype_digit( $value ) ? Subscription::get( (int) $value ) : null;
		if ( null === $sub || $user <= 0 || (int) $sub->order()->get_customer_id() !== $user ) {
			wc_print_notice( __( 'That subscription couldn’t be found.', 'ashbi-subscriptions' ), 'error' );
			return;
		}
		$confirm = isset( $_GET['ashbsb_confirm'] ) && 'cancel' === $_GET['ashbsb_confirm']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the confirm form; nothing changes.
		$unpaid  = $sub->unpaid_renewal_id();
		$renewal = $unpaid > 0 ? wc_get_order( $unpaid ) : false;
		wc_get_template(
			'myaccount/ashbsb-subscription.php',
			array(
				'subscription' => $sub,
				'actions'      => Actions::available( $sub ),
				'confirm'      => $confirm,
				'cards'        => Actions::cards( $user ),
				'pay_url'      => $renewal instanceof \WC_Order ? (string) $renewal->get_checkout_payment_url() : '',
				'url'          => self::url( $sub->id() ),
			),
			'',
			ASHBSB_DIR . 'templates/'
		);
	}

	/**
	 * Kit styles on the Subscriptions page only.
	 */
	public static function enqueue(): void {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::SLUG ) ) {
			\Ashbi\Subscriptions\Looks::enqueue();
			wp_enqueue_style( 'ashbsb-account', ASHBSB_URL . 'assets/css/account.css', array( 'ashbsb-ui' ), ASHBSB_VERSION );
		}
	}

	/**
	 * URL of the page (or one subscription on it).
	 *
	 * @param int $id Subscription ID, or 0 for the list.
	 */
	public static function url( int $id = 0 ): string {
		return (string) wc_get_endpoint_url( self::SLUG, $id > 0 ? (string) $id : '', wc_get_page_permalink( 'myaccount' ) );
	}

	/**
	 * Flush rewrite rules once after activation, so the page URL works. Also when the page's rule is missing:
	 * on a network-activated multisite the activation hook only runs for the main site, so the other sites
	 * would show "not found". That repair runs at most once per plugin version per site.
	 */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSH ) ) {
			delete_option( self::FLUSH );
			flush_rewrite_rules( false );
			return;
		}
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || array() === $rules || self::has_rule( $rules ) || ASHBSB_VERSION === get_option( self::RULES_CHECKED ) ) {
			return; // Plain permalinks (no rules), or the rule is there, or it was already repaired for this version.
		}
		update_option( self::RULES_CHECKED, ASHBSB_VERSION, false );
		flush_rewrite_rules( false );
	}

	/**
	 * Whether the saved rewrite rules include the page.
	 *
	 * @param array $rules Rewrite rules (regex => query).
	 */
	private static function has_rule( array $rules ): bool {
		foreach ( array_keys( $rules ) as $regex ) {
			if ( false !== strpos( (string) $regex, self::SLUG ) ) {
				return true;
			}
		}
		return false;
	}
}
