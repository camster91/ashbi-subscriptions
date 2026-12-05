<?php
/**
 * Integration (review M9): Stripe's express buttons (Apple Pay, Google Pay) are hidden on product pages that offer
 * "Subscribe and save", because they buy the product at once and skip the subscribe choice. Other products keep them.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Product\AdminFields;

require __DIR__ . '/helpers.php';

$ashbsb_make = static function ( array $plan ): WP_Post {
	$p = new WC_Product_Simple();
	$p->set_name( 'Express test' );
	$p->set_regular_price( '10' );
	AdminFields::save_from( $p, $plan );
	return get_post( $p->save() );
};
$ashbsb_subscribable = $ashbsb_make( array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ) ) );
$ashbsb_plain        = $ashbsb_make( array() );

// The Stripe plugin asks this filter whether to hide its express buttons on a product page ("true" hides them).
ashbsb_check( true === (bool) apply_filters( 'wc_stripe_hide_payment_request_on_product_page', false, $ashbsb_subscribable ), 'subscribable product: express buttons hidden' );
ashbsb_check( false === (bool) apply_filters( 'wc_stripe_hide_payment_request_on_product_page', false, $ashbsb_plain ), 'plain product: express buttons kept' );
ashbsb_check( true === (bool) apply_filters( 'wc_stripe_hide_payment_request_on_product_page', true, $ashbsb_plain ), 'a store that hid them everywhere keeps them hidden' );

echo "OK review-j-express\n";
