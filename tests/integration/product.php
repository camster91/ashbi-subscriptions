<?php
/**
 * Integration: subscription settings on products.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Product\Plan;

require __DIR__ . '/helpers.php';

$ashbsb_p = new WC_Product_Simple();
$ashbsb_p->set_name( 'Coffee' );
$ashbsb_p->set_regular_price( '22' );
AdminFields::save_from(
	$ashbsb_p,
	array(
		'ashbsb_enabled'     => 'yes',
		'ashbsb_frequencies' => array( '2_week', '1_month', 'bogus' ),
		'ashbsb_discount'    => '10',
		'ashbsb_trial_days'  => '0',
	)
);
$ashbsb_id   = $ashbsb_p->save();
$ashbsb_plan = Plan::for_product( wc_get_product( $ashbsb_id ) );
ashbsb_check( $ashbsb_plan instanceof Plan, 'plan loads' );
ashbsb_check( $ashbsb_plan->offers( '2_week' ) && $ashbsb_plan->offers( '1_month' ), 'frequencies saved' );
ashbsb_check( ! $ashbsb_plan->offers( 'bogus' ), 'bogus frequency dropped' );
ashbsb_check( 10.0 === $ashbsb_plan->discount(), 'discount saved' );
ashbsb_check( '2_week,1_month' === wc_get_product( $ashbsb_id )->get_meta( Plan::FREQUENCIES ), 'stored as comma list' );

// Turned off.
$ashbsb_off = wc_get_product( $ashbsb_id );
AdminFields::save_from( $ashbsb_off, array( 'ashbsb_frequencies' => array( '2_week' ) ) );
$ashbsb_off->save();
ashbsb_check( null === Plan::for_product( wc_get_product( $ashbsb_id ) ), 'disabled means no plan' );

// On but no frequencies.
$ashbsb_none = wc_get_product( $ashbsb_id );
AdminFields::save_from( $ashbsb_none, array( 'ashbsb_enabled' => 'yes' ) );
$ashbsb_none->save();
ashbsb_check( null === Plan::for_product( wc_get_product( $ashbsb_id ) ), 'no frequencies means no plan' );

// Not a simple product.
$ashbsb_var = new WC_Product_Variable();
$ashbsb_var->set_name( 'Variable' );
AdminFields::save_from( $ashbsb_var, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '1_month' ) ) );
$ashbsb_var_id = $ashbsb_var->save();
ashbsb_check( null === Plan::for_product( wc_get_product( $ashbsb_var_id ) ), 'variable product has no plan' );
ashbsb_check( null === Plan::for_product( null ) && null === Plan::for_product( 123 ), 'non-products have no plan' );

// Admin panel.
global $post, $thepostid, $product_object;
$thepostid      = $ashbsb_id;
$post           = get_post( $ashbsb_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$product_object = wc_get_product( $ashbsb_id );
ob_start();
AdminFields::panel();
$ashbsb_html = ob_get_clean();
ashbsb_check( 8 === substr_count( $ashbsb_html, 'name="ashbsb_frequencies[]"' ), 'one checkbox per allowed frequency' );
ashbsb_check( false !== strpos( $ashbsb_html, 'id="ashbsb_product_data"' ), 'panel id' );

echo "OK product\n";
