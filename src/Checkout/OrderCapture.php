<?php
/**
 * Saves the cart's subscription choice on the order at checkout (classic and block checkout).
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Checkout;

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Product\Plan;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Copies the frequency onto the subscription line and the agreed terms and trial onto the order,
 * so the subscription starts with exactly what the shopper agreed to, even if the product changes later.
 */
final class OrderCapture {

	public const LINE_FREQUENCY = '_ashbsb_frequency';
	public const TERMS          = '_ashbsb_checkout_terms';
	public const TRIAL          = '_ashbsb_checkout_trial';
	public const UNIT_PRICE     = '_ashbsb_unit_price';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'line_item' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'order' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'order' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( self::class, 'hide_line_meta' ) );
	}

	/**
	 * Keep our internal line-item meta out of the admin order screen (the Subscription box shows it in words).
	 *
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public static function hide_line_meta( $keys ): array {
		$keys   = is_array( $keys ) ? $keys : array();
		$keys[] = self::LINE_FREQUENCY;
		$keys[] = self::UNIT_PRICE;
		return $keys;
	}

	/**
	 * Mark a subscription line with its frequency.
	 *
	 * @param WC_Order_Item_Product $item   Line item being created.
	 * @param string                $key    Cart item key.
	 * @param array                 $values Cart item.
	 */
	public static function line_item( $item, $key, $values ): void {
		if ( $item instanceof WC_Order_Item_Product && is_array( $values ) && isset( $values['ashbsb']['frequency'] ) ) {
			$item->update_meta_data( self::LINE_FREQUENCY, (string) $values['ashbsb']['frequency'] );
			// What each renewal charges per unit (before tax), even when today's line is free for a trial.
			$product = wc_get_product( (int) ( $values['product_id'] ?? 0 ) );
			$plan    = Plan::for_product( $product );
			// Stored before tax, like WooCommerce line subtotals, so tax-inclusive stores aren't taxed twice on renewal.
			$unit    = null !== $plan
				? (float) wc_get_price_excluding_tax( $product, array( 'price' => $plan->price( (float) $product->get_price(), wc_get_price_decimals() ) ) )
				: (float) $item->get_subtotal() / max( 1, $item->get_quantity() );
			$item->update_meta_data( self::UNIT_PRICE, wc_format_decimal( $unit ) );
		}
	}

	/**
	 * Save the terms and trial the shopper saw. Saved with the order by WooCommerce.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public static function order( $order ): void {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $order instanceof WC_Order || ! $cart instanceof WC_Cart || ! CartRules::has_subscription( $cart ) ) {
			return;
		}
		$order->update_meta_data( self::TERMS, CartRules::terms_for_cart( $cart ) );
		$order->update_meta_data( self::TRIAL, (string) CartRules::trial_for( $cart ) ); // 0 for a customer who already had a trial.
	}

	/**
	 * The subscription frequency key saved on an order's lines, or null.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function frequency_of( WC_Order $order ): ?string {
		foreach ( $order->get_items() as $item ) {
			$key = (string) $item->get_meta( self::LINE_FREQUENCY );
			if ( '' !== $key ) {
				try {
					return Frequency::from_key( $key )->key();
				} catch ( \InvalidArgumentException $e ) {
					return null;
				}
			}
		}
		return null;
	}
}
