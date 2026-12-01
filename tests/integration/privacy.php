<?php
/**
 * Integration: the customer's cancel reason is covered by WooCommerce's personal data exporter and eraser,
 * and isn't copied into an order note (which the eraser would leave).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Actions;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$export = apply_filters( 'woocommerce_privacy_export_order_personal_data_meta', array() );
$erase  = apply_filters( 'woocommerce_privacy_remove_order_personal_data_meta', array() );
ashbsb_check( isset( $export[ Actions::REASON ] ), 'exported' );
ashbsb_check( isset( $erase[ Actions::REASON ] ), 'erased' );

$user = (int) ( get_user_by( 'login', 'ashbsb_owner' ) ? get_user_by( 'login', 'ashbsb_owner' )->ID : wp_create_user( 'ashbsb_owner', wp_generate_password(), 'owner@example.com' ) );
$o    = wc_create_order( array( 'customer_id' => $user ) );
$o->save();
$next = new DateTimeImmutable( '+9 days', new DateTimeZone( 'UTC' ) );
$sub  = Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $next->format( 'j' ), 'active', $next, 'T' );
Actions::apply( $sub, $user, 'cancel', array( 'reason' => 'My private reason 7731' ) );
$notes = wc_get_order_notes( array( 'order_id' => $sub->id() ) );
ashbsb_check( array() === array_filter( $notes, static fn( $n ) => false !== strpos( $n->content, '7731' ) ), 'reason not copied into order notes' );
ashbsb_check( 'My private reason 7731' === Subscription::get_fresh( $sub->id() )->order()->get_meta( Actions::REASON ), 'reason kept on the order' );

echo "OK privacy\n";
