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

	public const MIN_VERSION = '10.0.0'; // WC_Stripe_Order_Helper's instance methods arrived in 10.0.
	public const OUR_INTENT  = '_ashbsb_charge_intent';

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'wc_stripe_force_save_payment_method', array( self::class, 'force_save' ), 10, 2 );
		add_filter( 'ashbsb_payer', array( self::class, 'payer' ), 10, 2 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'remember_card' ) );
		// A free trial of a virtual product makes a $0 cart, and WooCommerce then skips payment, so no card would be
		// saved and renewals would fall back to manual. These keep Stripe in the checkout (classic, block and
		// order-pay) so it saves the card with a SetupIntent.
		add_filter( 'woocommerce_cart_needs_payment', array( self::class, 'cart_needs_payment' ), 10, 2 );
		add_filter( 'woocommerce_order_needs_payment', array( self::class, 'order_needs_payment' ), 10, 3 );
		// One-off methods (Klarna, Afterpay, iDEAL…) can't be charged again, so a subscription bought with one
		// could never renew automatically.
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'hide_one_off_methods' ) );
		// Express buttons (Apple Pay, Google Pay) on a product page buy the product at once, skipping the subscribe choice.
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', array( self::class, 'hide_express_buttons' ), 10, 2 );
		// Say on the renewal why a Stripe subscription was invoiced instead of charged.
		add_filter( 'ashbsb_invoice_reason', array( self::class, 'invoice_reason' ), 10, 2 );
	}

	/**
	 * Hide the Stripe plugin's express buttons on product pages that offer "Subscribe and save". They stay on
	 * other products, and in the cart and checkout, where the subscription choice is already in the cart.
	 *
	 * @param bool  $hide Whether the Stripe plugin will hide them.
	 * @param mixed $post The product page's post.
	 */
	public static function hide_express_buttons( $hide, $post = null ): bool {
		if ( $hide ) {
			return true;
		}
		$id = $post instanceof \WP_Post ? (int) $post->ID : (int) get_the_ID();
		return $id > 0 && null !== \Ashbi\Subscriptions\Product\Plan::for_product( wc_get_product( $id ) );
	}

	/**
	 * Hide Stripe payment methods that can't be charged again later when the cart has a subscription.
	 * Cards, SEPA Direct Debit and other reusable methods stay; other payment plugins are untouched.
	 *
	 * @param array $gateways Available gateways by ID.
	 * @return array
	 */
	public static function hide_one_off_methods( $gateways ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! is_array( $gateways ) || ! $cart instanceof WC_Cart || ! CartRules::has_subscription( $cart ) ) {
			return $gateways;
		}
		foreach ( $gateways as $id => $gateway ) {
			if ( self::is_stripe( (string) $id ) && is_object( $gateway ) && method_exists( $gateway, 'is_reusable' ) && ! $gateway->is_reusable() ) {
				unset( $gateways[ $id ] );
			}
		}
		return $gateways;
	}

	/**
	 * A cart with a subscription needs payment, even at $0, when an automatic (Stripe) gateway is available.
	 * The Store API (block checkout) reads the same value.
	 *
	 * @param bool         $needs Current value.
	 * @param WC_Cart|null $cart  Cart.
	 */
	public static function cart_needs_payment( $needs, $cart = null ): bool {
		if ( $needs ) {
			return true;
		}
		$cart = $cart instanceof WC_Cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		return $cart instanceof WC_Cart && CartRules::has_subscription( $cart ) && self::can_renew();
	}

	/**
	 * A $0 first order of a subscription, paid with Stripe and not yet started, needs payment, so the block
	 * checkout and the order-pay page send it to Stripe to save the card. Renewals and other methods are unchanged.
	 *
	 * @param bool          $needs  Current value.
	 * @param WC_Order|null $order  Order.
	 * @param string[]      $valid  Statuses that may be paid.
	 */
	public static function order_needs_payment( $needs, $order = null, $valid = array() ): bool {
		if ( $needs ) {
			return true;
		}
		if ( ! $order instanceof WC_Order || (float) $order->get_total() > 0 || '' !== (string) $order->get_meta( Subscription::PARENT ) ) {
			return false;
		}
		if ( ! $order->has_status( is_array( $valid ) && array() !== $valid ? $valid : array( 'pending', 'failed' ) ) ) {
			return false;
		}
		if ( null === OrderCapture::frequency_of( $order ) || null !== Subscription::get( $order->get_id() ) ) {
			return false;
		}
		$method = (string) $order->get_payment_method();
		return '' === $method ? self::can_renew() : self::enabled( $method );
	}

	/**
	 * Whether any enabled Stripe gateway can charge renewals automatically, so new customers can subscribe by card.
	 */
	public static function can_renew(): bool {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		foreach ( array_keys( (array) $gateways ) as $id ) {
			if ( self::enabled( (string) $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this Stripe gateway is turned on and can charge renewals automatically.
	 *
	 * @param string $method Payment method ID.
	 */
	private static function enabled( string $method ): bool {
		$gateway = self::is_stripe( $method ) ? self::gateway( $method ) : null;
		return null !== $gateway && isset( $gateway->enabled ) && 'yes' === $gateway->enabled && self::available( $method ) && self::reusable( $method );
	}

	/**
	 * Whether the Stripe plugin is active, new enough, and has the helper renewals rely on.
	 */
	public static function plugin_ok(): bool {
		return defined( 'WC_STRIPE_VERSION' ) && self::supports_version( (string) WC_STRIPE_VERSION ) && class_exists( 'WC_Stripe_Order_Helper' );
	}

	/**
	 * Why a subscription's renewals are sent as invoices, or '' when they are charged automatically.
	 * Makes the same checks as available() and reusable(), so it is '' exactly when payer() charges automatically.
	 *
	 * @param Subscription $sub Subscription.
	 * @return string '', not_stripe, stripe_plugin, gateway_missing, saved_cards or one_off.
	 */
	public static function renewal_reason( Subscription $sub ): string {
		$order  = $sub->order();
		$method = (string) $order->get_payment_method();
		if ( ! self::is_stripe( $method ) ) {
			return 'not_stripe';
		}
		if ( ! self::plugin_ok() ) {
			return 'stripe_plugin';
		}
		$gateway = self::gateway( $method );
		if ( null === $gateway || ! method_exists( $gateway, 'process_subscription_payment' ) || ! method_exists( $gateway, 'prepare_order_source' ) ) {
			return 'gateway_missing';
		}
		// One-off methods (Klarna, Afterpay…) are invoiced whatever the store's settings, so say that first.
		if ( ! self::reusable( $method, $order ) ) {
			return 'one_off';
		}
		return method_exists( $gateway, 'is_saved_cards_enabled' ) && ! $gateway->is_saved_cards_enabled() ? 'saved_cards' : '';
	}

	/**
	 * Whether saved cards are off on a Stripe gateway that is turned on, or that live subscriptions use.
	 *
	 * @param string[] $methods Payment method IDs used by live subscriptions.
	 */
	public static function saved_cards_problem( array $methods ): bool {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		foreach ( (array) $gateways as $id => $gateway ) {
			$id = (string) $id;
			if ( ! self::is_stripe( $id ) || ! is_object( $gateway ) || ! method_exists( $gateway, 'is_saved_cards_enabled' ) ) {
				continue;
			}
			$on = isset( $gateway->enabled ) && 'yes' === $gateway->enabled;
			if ( ( $on || in_array( $id, $methods, true ) ) && ! $gateway->is_saved_cards_enabled() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stripe payment methods used by live subscriptions that can no longer renew automatically because their gateway
	 * is gone (or lost its renewal methods). Checked only once the Stripe plugin itself is fine.
	 *
	 * @param string[] $methods Payment method IDs used by live subscriptions.
	 * @return string[]
	 */
	public static function missing_methods( array $methods ): array {
		$missing = array();
		foreach ( $methods as $method ) {
			$method  = (string) $method;
			$gateway = self::is_stripe( $method ) ? self::gateway( $method ) : null;
			if ( self::is_stripe( $method ) && ( null === $gateway || ! method_exists( $gateway, 'process_subscription_payment' ) || ! method_exists( $gateway, 'prepare_order_source' ) ) ) {
				$missing[] = $method;
			}
		}
		sort( $missing );
		return array_values( array_unique( $missing ) );
	}

	/**
	 * Whether the main Stripe gateway is in test mode; null when it isn't there. Reads the setting only, never keys.
	 */
	public static function test_mode(): ?bool {
		$gateway = self::gateway( 'stripe' );
		if ( null === $gateway || ! method_exists( $gateway, 'get_option' ) ) {
			return null;
		}
		return 'yes' === $gateway->get_option( 'testmode' );
	}

	/**
	 * Filter callback: the reason a Stripe subscription's renewal was invoiced, for its order note.
	 *
	 * @param string $why Reason so far.
	 * @param mixed  $sub Subscription.
	 */
	public static function invoice_reason( $why, $sub ): string {
		if ( '' !== (string) $why || ! $sub instanceof Subscription ) {
			return (string) $why;
		}
		$code = self::renewal_reason( $sub );
		// Only a subscription that should have been charged gets the note: Klarna or Afterpay is always invoiced.
		return in_array( $code, array( '', 'not_stripe', 'one_off' ), true ) ? '' : \Ashbi\Subscriptions\Admin\Readiness::reason_text( $code, $sub->order() );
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
		if ( null === $gateway || ! method_exists( $gateway, 'process_subscription_payment' ) || ! method_exists( $gateway, 'prepare_order_source' ) ) {
			return false;
		}
		// With Stripe's "saved cards" off, the card is never kept for later, so an automatic charge could never work.
		return ! method_exists( $gateway, 'is_saved_cards_enabled' ) || (bool) $gateway->is_saved_cards_enabled();
	}

	/**
	 * Whether a Stripe payment method can be charged again later, so renewals can be automatic: cards and other
	 * reusable methods (as the Stripe plugin reports them), or an order whose payment was saved as a reusable
	 * payment method (for example iDEAL saved as SEPA Direct Debit). One-off methods such as Klarna, Afterpay
	 * or a plain iDEAL payment are not.
	 *
	 * @param string        $method Payment method ID.
	 * @param WC_Order|null $order  The order paid with it, if any.
	 */
	public static function reusable( string $method, ?WC_Order $order = null ): bool {
		$gateway = self::is_stripe( $method ) ? self::gateway( $method ) : null;
		if ( null === $gateway ) {
			return false;
		}
		return self::method_reusable( $gateway, $method, $order ) || ( null !== $order && self::has_saved_method( $order ) );
	}

	/**
	 * What the Stripe plugin says about the payment method itself.
	 *
	 * @param object        $gateway Gateway.
	 * @param string        $method  Payment method ID.
	 * @param WC_Order|null $order   Order, if any.
	 */
	private static function method_reusable( object $gateway, string $method, ?WC_Order $order ): bool {
		// The main "stripe" gateway can take several methods: ask the one the order was actually paid with.
		$type    = null !== $order ? (string) $order->get_meta( '_stripe_upe_payment_type' ) : '';
		$methods = isset( $gateway->payment_methods ) && is_array( $gateway->payment_methods ) ? $gateway->payment_methods : array();
		if ( '' !== $type && isset( $methods[ $type ] ) && is_object( $methods[ $type ] ) && method_exists( $methods[ $type ], 'is_reusable' ) ) {
			return (bool) $methods[ $type ]->is_reusable();
		}
		if ( method_exists( $gateway, 'is_reusable' ) ) {
			return (bool) $gateway->is_reusable();
		}
		// The main gateway (cards) and the older SEPA gateway keep a reusable payment method; anything else unknown is treated as one-off.
		return in_array( $method, array( 'stripe', 'stripe_sepa' ), true );
	}

	/**
	 * Whether the order's Stripe payment method is one the customer saved (only reusable methods are saved).
	 *
	 * @param WC_Order $order Order.
	 */
	private static function has_saved_method( WC_Order $order ): bool {
		if ( ! class_exists( 'WC_Stripe_Order_Helper' ) || ! class_exists( 'WC_Payment_Tokens' ) || $order->get_customer_id() <= 0 ) {
			return false;
		}
		$source = (string) \WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $order );
		if ( '' === $source ) {
			return false;
		}
		foreach ( \WC_Payment_Tokens::get_customer_tokens( $order->get_customer_id() ) as $token ) {
			if ( $token->get_token() === $source && self::is_stripe( (string) $token->get_gateway_id() ) ) {
				return true;
			}
		}
		return false;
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
	 * Choose automatic payment for Stripe subscriptions whose payment method can be charged again.
	 * Others (Klarna, Afterpay, iDEAL…) renew manually: the customer gets the invoice with a pay link.
	 *
	 * @param Payer        $payer Current payer.
	 * @param Subscription $sub   Subscription.
	 */
	public static function payer( $payer, $sub ) {
		$method = $sub instanceof Subscription ? (string) $sub->order()->get_payment_method() : '';
		if ( $sub instanceof Subscription && self::available( $method ) && self::reusable( $method, $sub->order() ) ) {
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
		self::copy_ids( $parent, $renewal );
	}

	/**
	 * A renewal paid on the site with a Stripe card: renewals from now on use that card (and its mandate),
	 * so a customer who replaced an expired card isn't declined again next period.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function remember_card( $order_id ): void {
		$renewal = wc_get_order( (int) $order_id );
		if ( ! $renewal instanceof WC_Order || ! class_exists( 'WC_Stripe_Order_Helper' ) || ! self::is_stripe( (string) $renewal->get_payment_method() ) ) {
			return;
		}
		$parent = wc_get_order( (int) $renewal->get_meta( Subscription::PARENT ) );
		if ( ! $parent instanceof WC_Order || '' === (string) \WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $renewal ) ) {
			return;
		}
		$parent->set_payment_method( $renewal->get_payment_method() );
		$parent->set_payment_method_title( $renewal->get_payment_method_title() );
		self::copy_ids( $renewal, $parent );
	}

	/**
	 * Copy the Stripe plugin's customer, payment-method and mandate IDs between orders (IDs only, never card data).
	 *
	 * @param WC_Order $from Source order.
	 * @param WC_Order $to   Target order.
	 */
	private static function copy_ids( WC_Order $from, WC_Order $to ): void {
		$helper   = \WC_Stripe_Order_Helper::get_instance();
		$customer = (string) $helper->get_stripe_customer_id( $from );
		$source   = (string) $helper->get_stripe_source_id( $from );
		if ( '' === $source && method_exists( $helper, 'get_stripe_card_id' ) ) {
			$source = (string) $helper->get_stripe_card_id( $from );
		}
		if ( '' !== $customer ) {
			$helper->update_stripe_customer_id( $to, $customer );
		}
		if ( '' !== $source ) {
			$helper->update_stripe_source_id( $to, $source );
		}
		if ( method_exists( $helper, 'get_stripe_mandate_id' ) ) {
			$mandate = (string) $helper->get_stripe_mandate_id( $from );
			if ( '' !== $mandate ) {
				$helper->update_stripe_mandate_id( $to, $mandate );
			}
		}
		$to->save();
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
		$renewal = wc_get_order( $renewal->get_id() );
		if ( ! $renewal instanceof WC_Order || $renewal->is_paid() ) {
			return self::PAID;
		}
		// Only an unpaid (pending or failed) renewal of a subscription that is still billable is ever charged:
		// never a cancelled or refunded renewal, nor one whose subscription was cancelled, paused or trashed meanwhile.
		if ( ! \Ashbi\Subscriptions\Renewal\Runner::may_charge( $renewal ) ) {
			return self::SKIPPED;
		}
		if ( self::customer_paying( $renewal ) ) {
			return self::BUSY;
		}
		self::copy_card( $parent, $renewal );

		$needs_action = false;
		$threw        = false;
		$listen       = static function () use ( &$needs_action ): void {
			$needs_action = true;
		};
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', $listen );
		try {
			$gateway->process_subscription_payment( (float) $renewal->get_total(), $renewal );
		} catch ( \Throwable $e ) {
			$threw = true;
			// Treated as a decline so retries and the pay link still happen; a charge that did go through
			// is seen as paid on the next read.
			wc_get_logger()->error( 'Renewal #' . $renewal->get_id() . ': ' . $e->getMessage(), array( 'source' => 'ashbi-subscriptions' ) );
		} finally {
			remove_action( 'wc_gateway_stripe_process_payment_authentication_required', $listen );
		}

		$fresh = wc_get_order( $renewal->get_id() );
		if ( $fresh instanceof WC_Order ) {
			$fresh->update_meta_data( self::OUR_INTENT, (string) \WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $fresh ) );
			$fresh->save();
		}
		if ( $fresh instanceof WC_Order && $fresh->is_paid() ) {
			return self::PAID;
		}
		if ( $threw ) {
			return self::FAILED;
		}
		if ( $needs_action ) {
			return self::ACTION_NEEDED;
		}
		return $fresh instanceof WC_Order && $fresh->has_status( array( 'pending', 'on-hold' ) ) ? self::PENDING : self::FAILED;
	}

	/**
	 * Whether the customer started paying this order on the site within the last hour (a payment intent that
	 * isn't one of ours), e.g. they are in their bank's approval screen. Charging now could take the money twice.
	 *
	 * @param WC_Order $renewal Renewal order.
	 */
	private static function customer_paying( WC_Order $renewal ): bool {
		$intent   = (string) \WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $renewal );
		$modified = $renewal->get_date_modified();
		return '' !== $intent
			&& (string) $renewal->get_meta( self::OUR_INTENT ) !== $intent
			&& null !== $modified
			&& $modified->getTimestamp() > time() - HOUR_IN_SECONDS;
	}
}
