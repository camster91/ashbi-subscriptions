<?php
/**
 * The only code that touches the official WooCommerce Stripe plugin.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Stripe;

use Ashbi\Subscriptions\Cart\CartRules;
use Ashbi\Subscriptions\Checkout\OrderCapture;
use Ashbi\Subscriptions\Renewal\AutoPayer;
use Ashbi\Subscriptions\Renewal\Payer;
use Ashbi\Subscriptions\Subscription;
use WC_Cart;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the Stripe plugin's own renewal method, so its payment intents, mandates, locks and errors apply.
 * Only the plugin's customer and payment-method IDs are copied between orders; no card data passes through here.
 * When the plugin is missing, too old, or changed, renewals fall back to manual payment.
 */
final class StripeGateway implements Charger {

	public const MIN_VERSION = '9.0.0';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'wc_stripe_force_save_payment_method', array( self::class, 'force_save' ), 10, 2 );
		add_filter( 'ashbsb_payer', array( self::class, 'payer' ), 10, 2 );
	}

	/**
	 * Whether a Stripe plugin version is supported.
	 *
	 * @param string $version Version.
	 */
	public static function supports_version( string $version ): bool {
		return version_compare( $version, self::MIN_VERSION, '>=' );
	}

	/**
	 * Whether a payment method ID belongs to the Stripe plugin.
	 *
	 * @param string $method Payment method ID.
	 */
	public static function is_stripe( string $method ): bool {
		return 'stripe' === $method || 0 === strpos( $method, 'stripe_' );
	}

	/**
	 * Whether renewals for this payment method can be charged automatically.
	 *
	 * @param string $method Payment method ID.
	 */
	public static function available( string $method ): bool {
		if ( ! defined( 'WC_STRIPE_VERSION' ) || ! self::supports_version( (string) WC_STRIPE_VERSION ) || ! self::is_stripe( $method ) || ! class_exists( 'WC_Stripe_Order_Helper' ) ) {
			return false;
		}
		$gateway = self::gateway( $method );
		return null !== $gateway && method_exists( $gateway, 'process_subscription_payment' ) && method_exists( $gateway, 'prepare_order_source' );
	}

	/**
	 * The registered gateway object, or null.
	 *
	 * @param string $method Payment method ID.
	 */
	private static function gateway( string $method ): ?object {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways[ $method ] ) && is_object( $gateways[ $method ] ) ? $gateways[ $method ] : null;
	}

	/**
	 * Ask the Stripe plugin to save the card when the order (or, before an order exists, the cart) has a subscription.
	 *
	 * @param bool       $save     Current value.
	 * @param int|string $order_id Order ID, if any.
	 */
	public static function force_save( $save, $order_id = null ): bool {
		if ( $save ) {
			return true;
		}
		$order = $order_id ? wc_get_order( (int) $order_id ) : false;
		if ( $order instanceof WC_Order ) {
			return null !== OrderCapture::frequency_of( $order );
		}
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		return $cart instanceof WC_Cart && CartRules::has_subscription( $cart );
	}

	/**
	 * Choose automatic payment for Stripe subscriptions.
	 *
	 * @param Payer        $payer Current payer.
	 * @param Subscription $sub   Subscription.
	 */
	public static function payer( $payer, $sub ) {
		if ( $sub instanceof Subscription && self::available( (string) $sub->order()->get_payment_method() ) ) {
			$charger = apply_filters( 'ashbsb_charger', new self(), $sub );
			return new AutoPayer( $charger instanceof Charger ? $charger : new self() );
		}
		return $payer;
	}

	/**
	 * Copy the saved card (the Stripe plugin's customer and payment-method IDs) from the first order.
	 *
	 * @param WC_Order $parent  First order.
	 * @param WC_Order $renewal Renewal order.
	 */
	public static function copy_card( WC_Order $parent, WC_Order $renewal ): void {
		$helper   = \WC_Stripe_Order_Helper::get_instance();
		$customer = (string) $helper->get_stripe_customer_id( $parent );
		$source   = (string) $helper->get_stripe_source_id( $parent );
		if ( '' === $source && method_exists( $helper, 'get_stripe_card_id' ) ) {
			$source = (string) $helper->get_stripe_card_id( $parent );
		}
		if ( '' !== $customer ) {
			$helper->update_stripe_customer_id( $renewal, $customer );
		}
		if ( '' !== $source ) {
			$helper->update_stripe_source_id( $renewal, $source );
		}
		$renewal->save();
	}

	/**
	 * Charge through the Stripe plugin and read what happened.
	 *
	 * @param WC_Order $renewal Renewal order.
	 */
	public function charge( WC_Order $renewal ): string {
		$method  = (string) $renewal->get_payment_method();
		$gateway = self::available( $method ) ? self::gateway( $method ) : null;
		$parent  = wc_get_order( (int) $renewal->get_meta( Subscription::PARENT ) );
		if ( null === $gateway || ! $parent instanceof WC_Order ) {
			return self::FAILED;
		}
		self::copy_card( $parent, $renewal );

		$needs_action = false;
		$listen       = static function () use ( &$needs_action ): void {
			$needs_action = true;
		};
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', $listen );
		try {
			$gateway->process_subscription_payment( (float) $renewal->get_total(), $renewal );
		} finally {
			remove_action( 'wc_gateway_stripe_process_payment_authentication_required', $listen );
		}

		$fresh = wc_get_order( $renewal->get_id() );
		if ( $fresh instanceof WC_Order && $fresh->is_paid() ) {
			return self::PAID;
		}
		if ( $needs_action ) {
			return self::ACTION_NEEDED;
		}
		return $fresh instanceof WC_Order && $fresh->has_status( 'pending' ) ? self::PENDING : self::FAILED;
	}
}
