<?php
/**
 * Boots the plugin once requirements pass.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin entry.
 */
final class Plugin {

	/**
	 * Hook everything up.
	 */
	public static function boot(): void {
		// HPOS and block checkout compatibility are declared from the main file.
		Product\AdminFields::register();
		Product\BuyBox::register();
		Cart\CartRules::register();
		Checkout\OrderCapture::register();
		Checkout\Starter::register();
		Renewal\Schedule::register();
		Renewal\PaymentEvents::register();
		Renewal\Retries::register();
		Stripe\StripeGateway::register();
		Emails\Emails::register();
		Admin\Settings::register();
		Admin\Notice::register();
		Privacy::register();
		Account\Endpoint::register();
		Account\Handler::register();
		if ( is_admin() ) {
			Admin\OrdersList::register();
			Admin\OrderBox::register();
		}
	}

	/**
	 * Tell WooCommerce we support its order tables (HPOS) and the cart and checkout blocks.
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ASHBSB_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ASHBSB_FILE, true );
		}
	}
}
