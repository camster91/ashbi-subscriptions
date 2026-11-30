<?php
/**
 * The "One-time or subscribe" choice on the product page.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Product;

use Ashbi\Subscriptions\Terms;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Plain radio inputs inside the add-to-cart form. Works without JavaScript.
 */
final class BuyBox {

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_add_to_cart_button', array( self::class, 'output' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Print the buy box for the current product.
	 */
	public static function output(): void {
		global $product;
		$plan = Plan::for_product( $product );
		if ( null === $plan ) {
			return;
		}
		echo self::html( $product, $plan ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in html().
	}

	/**
	 * Load the kit and buy box styles on product pages that offer a subscription.
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		if ( null === Plan::for_product( wc_get_product( get_queried_object_id() ) ) ) {
			return;
		}
		wp_enqueue_style( 'ashbsb-ui', ASHBSB_URL . 'assets/ashbi-ui/front.css', array(), ASHBSB_VERSION );
		wp_enqueue_style( 'ashbsb-buybox', ASHBSB_URL . 'assets/css/buybox.css', array( 'ashbsb-ui' ), ASHBSB_VERSION );
	}

	/**
	 * The buy box markup.
	 *
	 * @param WC_Product $product Product.
	 * @param Plan       $plan    Its plan.
	 */
	public static function html( WC_Product $product, Plan $plan ): string {
		$base      = (float) $product->get_price();
		$sub_price = $plan->price( $base, wc_get_price_decimals() );
		// Shown the way WooCommerce shows this product's price (with or without tax).
		$base_shown = (float) wc_get_price_to_display( $product );
		$sub_shown  = (float) wc_get_price_to_display( $product, array( 'price' => $sub_price ) );
		$discount  = $plan->discount();

		if ( $discount > 0 ) {
			$sub_label = sprintf(
				/* translators: %s: discount percentage, e.g. "10". */
				__( 'Subscribe and save %s%%', 'ashbi-subscriptions' ),
				wc_format_localized_decimal( (string) ( floor( $discount ) === $discount ? (int) $discount : $discount ) )
			);
		} else {
			$sub_label = __( 'Subscribe', 'ashbi-subscriptions' );
		}

		$out  = '<fieldset class="ashbsb-ui ashbsb-buybox" data-ashbsb-look="minimal">';
		$out .= '<input type="hidden" name="ashbsb_product" value="' . esc_attr( (string) $product->get_id() ) . '">';
		$out .= '<legend class="screen-reader-text">' . esc_html__( 'How would you like to buy?', 'ashbi-subscriptions' ) . '</legend>';
		$out .= '<label class="ashbsb-buybox__option"><input type="radio" name="ashbsb_purchase" value="one_time" checked> <span class="ashbsb-buybox__name">' . esc_html__( 'One-time purchase', 'ashbi-subscriptions' ) . '</span> <span class="ashbsb-buybox__price">' . wp_kses_post( wc_price( $base_shown ) ) . '</span></label>';
		$out .= '<label class="ashbsb-buybox__option"><input type="radio" name="ashbsb_purchase" value="subscribe"> <span class="ashbsb-buybox__name">' . esc_html( $sub_label ) . '</span> <span class="ashbsb-buybox__price">' . wp_kses_post( wc_price( $sub_shown ) ) . '</span></label>';
		$out .= '<div class="ashbsb-buybox__frequencies" role="radiogroup" aria-label="' . esc_attr__( 'How often', 'ashbi-subscriptions' ) . '">';
		$first = true;
		foreach ( $plan->frequencies() as $frequency ) {
			$out  .= '<label class="ashbsb-pill"><input type="radio" name="ashbsb_frequency" value="' . esc_attr( $frequency->key() ) . '"' . ( $first ? ' checked' : '' ) . '> <span>' . esc_html( Terms::label( $frequency ) ) . '</span></label>';
			$first = false;
		}
		$out .= '</div>';
		if ( $plan->trial_days() > 0 ) {
			$out .= '<p class="ashbsb-buybox__note">' . esc_html(
				sprintf(
					/* translators: %d: free trial length in days. */
					_n( 'Your first %d day is free.', 'Your first %d days are free.', $plan->trial_days(), 'ashbi-subscriptions' ),
					$plan->trial_days()
				)
			) . '</p>';
		}
		$out .= '</fieldset>';
		return $out;
	}
}
