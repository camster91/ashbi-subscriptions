<?php
/**
 * Subscription rules for the cart: one frequency per cart, subscribe prices and terms.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Cart;

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Product\Plan;
use Ashbi\Subscriptions\Subscription;
use Ashbi\Subscriptions\Terms;
use Exception;
use WC_Cart;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into the standard WooCommerce cart.
 */
final class CartRules {

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_add_cart_item_data', array( self::class, 'cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'apply_prices' ), 20 );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart' ) );
		add_filter( 'woocommerce_get_item_data', array( self::class, 'item_data' ), 10, 2 );
		add_filter( 'woocommerce_checkout_registration_required', array( self::class, 'registration_required' ) );
		add_filter( 'woocommerce_checkout_registration_enabled', array( self::class, 'registration_required' ) );
		add_filter( 'woocommerce_add_cart_item', array( self::class, 'price_item' ), 20 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( self::class, 'price_item' ), 20 );
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'print_checkout_terms' ) );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'check_trial_at_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'check_trial_in_store_api' ) );
	}

	/**
	 * Whether a customer may have a free trial: only if no earlier subscription for their account or billing
	 * email had one. The ashbsb_allow_repeat_trial filter (default false) allows repeat trials.
	 *
	 * @param int    $user_id Customer user ID, or 0.
	 * @param string $email   Billing email, or ''.
	 */
	public static function trial_allowed( int $user_id, string $email ): bool {
		/**
		 * Filters whether a customer who already had a free trial gets another one.
		 *
		 * @param bool   $allow   Default false: one free trial per customer.
		 * @param int    $user_id Customer user ID, or 0.
		 * @param string $email   Billing email, or ''.
		 */
		if ( (bool) apply_filters( 'ashbsb_allow_repeat_trial', false, $user_id, $email ) ) {
			return true;
		}
		return ! self::had_trial( $user_id, $email );
	}

	/**
	 * Whether an earlier subscription (any status) for this account or billing email had a free trial.
	 *
	 * @param int    $user_id Customer user ID, or 0.
	 * @param string $email   Billing email, or ''.
	 */
	public static function had_trial( int $user_id, string $email ): bool {
		$query = array(
			'type'         => 'shop_order',
			'limit'        => 1,
			'return'       => 'ids',
			'meta_key'     => Subscription::TRIAL_END, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one customer's orders, only for carts with a trial.
			'meta_compare' => 'EXISTS',
		);
		if ( $user_id > 0 && array() !== (array) wc_get_orders( $query + array( 'customer_id' => $user_id ) ) ) {
			return true;
		}
		$email = sanitize_email( $email );
		return '' !== $email && array() !== (array) wc_get_orders( $query + array( 'billing_email' => $email ) );
	}

	/**
	 * Whether the shopper using this cart may have a free trial (their account, and the billing email they gave).
	 */
	public static function shopper_trial_allowed(): bool {
		$user  = get_current_user_id();
		$email = function_exists( 'WC' ) && WC()->customer ? (string) WC()->customer->get_billing_email() : '';
		if ( '' === $email && $user > 0 ) {
			$account = get_userdata( $user );
			$email   = $account ? (string) $account->user_email : '';
		}
		return self::trial_allowed( $user, $email );
	}

	/**
	 * The free trial days this shopper actually gets: the cart's trial, or 0 when they've had one before.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function trial_for( WC_Cart $cart ): int {
		$days = (int) self::trial_of( $cart );
		return $days > 0 && self::shopper_trial_allowed() ? $days : 0;
	}

	/**
	 * The words shown when a shopper has had a free trial before.
	 */
	private static function trial_used_message(): string {
		return __( 'You’ve already had a free trial, so this subscription starts with a payment today.', 'ashbi-subscriptions' );
	}

	/**
	 * Classic checkout: the billing email typed at checkout counts too. If it already had a free trial while the cart
	 * was priced with one, stop once, reprice the cart and explain, so nobody pays an amount they didn't see.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function check_trial_at_checkout( $data, $errors ): void {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart instanceof WC_Cart || ! $errors instanceof \WP_Error || (int) self::trial_of( $cart ) <= 0 ) {
			return;
		}
		$email = is_array( $data ) ? (string) ( $data['billing_email'] ?? '' ) : '';
		if ( self::trial_allowed( get_current_user_id(), $email ) || ! self::priced_as_trial( $cart ) ) {
			return;
		}
		if ( WC()->customer ) {
			WC()->customer->set_billing_email( $email );
		}
		$cart->calculate_totals();
		$errors->add( 'ashbsb_trial_used', self::trial_used_message() . ' ' . __( 'Check the new total and place your order again.', 'ashbi-subscriptions' ) );
	}

	/**
	 * Block checkout: the same check on the order about to be placed.
	 *
	 * @param mixed $order Order being placed.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the free trial was already used.
	 */
	public static function check_trial_in_store_api( $order ): void {
		if ( ! $order instanceof \WC_Order || (int) $order->get_meta( \Ashbi\Subscriptions\Checkout\OrderCapture::TRIAL ) <= 0 ) {
			return;
		}
		$user = $order->get_customer_id() > 0 ? $order->get_customer_id() : get_current_user_id();
		if ( self::trial_allowed( $user, (string) $order->get_billing_email() ) || ! class_exists( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class ) ) {
			return;
		}
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( $cart instanceof WC_Cart ) {
			$cart->calculate_totals();
		}
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'ashbsb_trial_used', esc_html( self::trial_used_message() . ' ' . __( 'Check the new total and place your order again.', 'ashbi-subscriptions' ) ), 400 );
	}

	/**
	 * Whether a subscription line in the cart is currently priced at 0 for a free trial.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	private static function priced_as_trial( WC_Cart $cart ): bool {
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['ashbsb']['frequency'], $item['data'] ) && $item['data'] instanceof WC_Product && 0.0 === (float) $item['data']->get_price() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Attach the chosen frequency to a cart item, or refuse the add.
	 *
	 * Throwing here makes WooCommerce show the message and skip the add.
	 *
	 * @param array $data       Cart item data.
	 * @param int   $product_id Product ID.
	 * @throws Exception When the choice isn't allowed.
	 */
	public static function cart_item_data( array $data, int $product_id ): array {
		if ( array_key_exists( 'ashbsb_frequency', $data ) ) {
			$key = (string) $data['ashbsb_frequency'];
			unset( $data['ashbsb_frequency'] );
		} else {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce's public add-to-cart form has no nonce; every value is checked against the product's own plan below.
			// The buy box names its own product, so other items added in the same request (gifts, bundles) are never touched.
			$owner    = isset( $_POST['ashbsb_product'] ) && is_string( $_POST['ashbsb_product'] ) ? absint( $_POST['ashbsb_product'] ) : 0;
			$purchase = isset( $_POST['ashbsb_purchase'] ) && is_string( $_POST['ashbsb_purchase'] ) ? sanitize_text_field( wp_unslash( $_POST['ashbsb_purchase'] ) ) : '';
			if ( $owner !== $product_id || 'subscribe' !== $purchase ) {
				return $data;
			}
			$key = isset( $_POST['ashbsb_frequency'] ) && is_string( $_POST['ashbsb_frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['ashbsb_frequency'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		}

		$plan = Plan::for_product( wc_get_product( $product_id ) );
		if ( null === $plan || ! $plan->offers( $key ) ) {
			throw new Exception( esc_html__( 'That delivery option isn’t available for this product.', 'ashbi-subscriptions' ) );
		}

		$cart    = function_exists( 'WC' ) ? WC()->cart : null;
		$current = $cart instanceof WC_Cart ? self::frequency_of( $cart ) : null;
		if ( null !== $current && $current !== $key ) {
			throw new Exception(
				esc_html(
					sprintf(
						/* translators: %s: how often the existing subscription renews, e.g. "every 2 weeks". */
						__( 'Your cart already has a subscription that renews %s. Check out first, then start the other one.', 'ashbi-subscriptions' ),
						Terms::label( Frequency::from_key( $current ) )
					)
				)
			);
		}

		$trial = $cart instanceof WC_Cart ? self::trial_of( $cart ) : null;
		if ( null !== $trial && $trial !== $plan->trial_days() ) {
			throw new Exception( esc_html__( 'Your cart already has a subscription with a different free trial. Check out first, then start the other one.', 'ashbi-subscriptions' ) );
		}

		$data['ashbsb'] = array( 'frequency' => $key );
		return $data;
	}

	/**
	 * The cart's subscription frequency key, or null.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function frequency_of( WC_Cart $cart ): ?string {
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['ashbsb']['frequency'] ) ) {
				return (string) $item['ashbsb']['frequency'];
			}
		}
		return null;
	}

	/**
	 * Whether the cart holds a subscription item.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function has_subscription( WC_Cart $cart ): bool {
		return null !== self::frequency_of( $cart );
	}

	/**
	 * Free trial days of the cart's subscription items (first found), or null without a subscription.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function trial_of( WC_Cart $cart ): ?int {
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['ashbsb']['frequency'] ) ) {
				$plan = Plan::for_product( wc_get_product( (int) $item['product_id'] ) );
				return $plan ? $plan->trial_days() : 0;
			}
		}
		return null;
	}

	/**
	 * Set subscribe prices. Always starts from a freshly loaded product, so repeated runs never compound.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function apply_prices( WC_Cart $cart ): void {
		foreach ( $cart->get_cart() as $item ) {
			self::price_item( $item );
		}
	}

	/**
	 * Set one cart line's subscribe price. Also runs when a line is added and when the cart is rebuilt
	 * from the session, so mini-carts show the right price before totals are calculated.
	 *
	 * @param array $item Cart item.
	 * @return array The same item.
	 */
	public static function price_item( $item ) {
		if ( ! is_array( $item ) || ! isset( $item['ashbsb']['frequency'], $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
			return $item;
		}
		$fresh = wc_get_product( (int) $item['product_id'] );
		$plan  = Plan::for_product( $fresh );
		if ( null !== $plan ) { // Without a plan the line keeps its base price and check_cart() blocks checkout.
			$free = $plan->trial_days() > 0 && self::shopper_trial_allowed(); // One free trial per customer.
			$item['data']->set_price( $free ? 0.0 : $plan->price( (float) $fresh->get_price(), wc_get_price_decimals() ) );
		}
		return $item;
	}

	/**
	 * Block checkout when the cart can't become one valid subscription.
	 */
	public static function check_cart(): void {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		$keys   = array();
		$trials = array();
		foreach ( $cart->get_cart() as $item ) {
			if ( ! isset( $item['ashbsb']['frequency'] ) ) {
				continue;
			}
			$key    = (string) $item['ashbsb']['frequency'];
			$keys[] = $key;
			$fresh  = wc_get_product( (int) $item['product_id'] );
			$plan   = Plan::for_product( $fresh );
			if ( null !== $plan ) {
				$trials[] = $plan->trial_days();
			}
			if ( null === $plan || ! $plan->offers( $key ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: product name. */
						esc_html__( '%s is no longer offered on that schedule. Remove it from your cart and add it again.', 'ashbi-subscriptions' ),
						esc_html( $fresh instanceof WC_Product ? $fresh->get_name() : __( 'A product', 'ashbi-subscriptions' ) )
					),
					'error'
				);
			}
		}
		if ( array() !== $trials && max( $trials ) > 0 && ! self::shopper_trial_allowed() && ! wc_has_notice( self::trial_used_message(), 'notice' ) ) {
			wc_add_notice( esc_html( self::trial_used_message() ), 'notice' );
		}
		if ( count( array_unique( $trials ) ) > 1 ) {
			wc_add_notice( esc_html__( 'Your cart has subscriptions with different free trials. Keep one, check out, then start the other one.', 'ashbi-subscriptions' ), 'error' );
		}
		if ( count( array_unique( $keys ) ) > 1 ) {
			wc_add_notice( esc_html__( 'Your cart has subscriptions on different schedules. Keep one schedule, check out, then start the other one.', 'ashbi-subscriptions' ), 'error' );
		}
	}

	/**
	 * What one renewal of this cart line costs, shown the way the cart shows prices (with or without tax).
	 * Ignores any free trial. Shipping is not included; the terms say "plus shipping" when it applies.
	 *
	 * @param array $cart_item Cart item.
	 */
	public static function renewal_amount( array $cart_item ): float {
		$fresh = wc_get_product( (int) ( $cart_item['product_id'] ?? 0 ) );
		$plan  = Plan::for_product( $fresh );
		if ( null === $plan ) {
			return 0.0;
		}
		return (float) wc_get_price_to_display(
			$fresh,
			array(
				'price'           => $plan->price( (float) $fresh->get_price(), wc_get_price_decimals() ),
				'qty'             => max( 1, (int) ( $cart_item['quantity'] ?? 1 ) ),
				'display_context' => 'cart',
			)
		);
	}

	/**
	 * Show the terms under the line (classic and block cart and checkout).
	 *
	 * @param array $item_data Displayed item data.
	 * @param array $cart_item Cart item.
	 */
	public static function item_data( array $item_data, array $cart_item ): array {
		if ( ! isset( $cart_item['ashbsb']['frequency'] ) ) {
			return $item_data;
		}
		$plan = Plan::for_product( wc_get_product( (int) ( $cart_item['product_id'] ?? 0 ) ) );
		if ( null === $plan ) {
			return $item_data;
		}
		$item_data[] = array(
			'key'   => __( 'Subscription', 'ashbi-subscriptions' ),
			'value' => Terms::sentence(
				self::plain_price( self::renewal_amount( $cart_item ) ),
				Frequency::from_key( (string) $cart_item['ashbsb']['frequency'] ),
				$plan->trial_days() > 0 && self::shopper_trial_allowed() ? $plan->trial_days() : 0,
				wc_shipping_enabled() && wc_get_product( (int) $cart_item['product_id'] )->needs_shipping()
			),
		);
		return $item_data;
	}

	/**
	 * Require an account, and allow creating one at checkout, when the cart has a subscription.
	 * Used for both "registration required" and "registration enabled", so a store with sign-up at
	 * checkout turned off can still sell a subscription to a new customer.
	 *
	 * @param bool $required Current value.
	 */
	public static function registration_required( bool $required ): bool {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return $required || ( $cart instanceof WC_Cart && self::has_subscription( $cart ) );
	}

	/**
	 * The terms sentence for the whole cart, or '' without a subscription. Shown at checkout and saved on the order.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function terms_for_cart( WC_Cart $cart ): string {
		$key = self::frequency_of( $cart );
		if ( null === $key ) {
			return '';
		}
		$total = 0.0;
		$ships = false;
		foreach ( $cart->get_cart() as $item ) {
			if ( ( $item['ashbsb']['frequency'] ?? null ) !== $key ) {
				continue;
			}
			$total += self::renewal_amount( $item );
			$ships  = $ships || ( wc_shipping_enabled() && $item['data'] instanceof WC_Product && $item['data']->needs_shipping() );
		}
		$trial = self::trial_for( $cart ); // check_cart() makes sure every subscription line has the same trial.
		return Terms::sentence( self::plain_price( $total ), Frequency::from_key( $key ), $trial, $ships );
	}

	/**
	 * Terms above the Place order button on the classic checkout.
	 */
	public static function print_checkout_terms(): void {
		$cart  = function_exists( 'WC' ) ? WC()->cart : null;
		$terms = $cart instanceof WC_Cart ? self::terms_for_cart( $cart ) : '';
		if ( '' !== $terms ) {
			printf( '<p class="ashbsb-terms">%s</p>', esc_html( $terms ) );
		}
	}

	/**
	 * A price as plain text, e.g. "$19.80".
	 *
	 * @param float $amount Amount.
	 */
	private static function plain_price( float $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
