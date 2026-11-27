<?php
/**
 * Integration: the product page buy box.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Product\AdminFields;
use Ashbi\Subscriptions\Product\BuyBox;
use Ashbi\Subscriptions\Product\Plan;

require __DIR__ . '/helpers.php';

$ashbsb_p = new WC_Product_Simple();
$ashbsb_p->set_name( 'Buy box' );
$ashbsb_p->set_regular_price( '22' );
AdminFields::save_from( $ashbsb_p, array( 'ashbsb_enabled' => 'yes', 'ashbsb_frequencies' => array( '2_week', '1_month' ), 'ashbsb_discount' => '10' ) );
$ashbsb_p    = wc_get_product( $ashbsb_p->save() );
$ashbsb_html = BuyBox::html( $ashbsb_p, Plan::for_product( $ashbsb_p ) );

ashbsb_check( false !== strpos( $ashbsb_html, 'name="ashbsb_purchase" value="one_time" checked' ), 'one-time checked by default' );
ashbsb_check( false !== strpos( $ashbsb_html, 'name="ashbsb_purchase" value="subscribe"' ), 'subscribe option' );
ashbsb_check( false !== strpos( $ashbsb_html, 'Subscribe and save 10%' ), 'discount label' );
ashbsb_check( false !== strpos( $ashbsb_html, '19.80' ), 'subscribe price' );
ashbsb_check( false !== strpos( $ashbsb_html, 'value="2_week" checked' ) && false !== strpos( $ashbsb_html, 'value="1_month"' ), 'frequency pills, first checked' );
ashbsb_check( false !== strpos( $ashbsb_html, 'every 2 weeks' ), 'frequency label' );
ashbsb_check( false !== strpos( $ashbsb_html, 'data-ashbsb-look="minimal"' ), 'kit look' );

$ashbsb_zero = new Plan( Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '1_month' ) ) );
$ashbsb_zero_html = BuyBox::html( $ashbsb_p, $ashbsb_zero );
ashbsb_check( false !== strpos( $ashbsb_zero_html, '>Subscribe<' ) && false === strpos( $ashbsb_zero_html, 'save' ), 'no discount, no "save"' );

echo "OK buybox\n";
