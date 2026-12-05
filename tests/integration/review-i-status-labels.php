<?php
/**
 * Integration (review M6): order notes name statuses in words ("Payment failed"), not their stored codes ("past_due").
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$ashbsb_sub = Subscription::start( wc_create_order( array( 'customer_id' => 1 ) ), Frequency::from( 'month', 1 ), 1, 'active', new DateTimeImmutable( '+1 month', new DateTimeZone( 'UTC' ) ), 'T' );
ashbsb_check( $ashbsb_sub->move_to( 'pending_cancel', 'customer asked' ), 'setup: cancel at period end' );
$ashbsb_notes = implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $ashbsb_sub->id() ) ), 'content' ) );
ashbsb_check( false !== strpos( $ashbsb_notes, 'Subscription Active → Cancels at period end — customer asked' ), 'note uses the status names, got: ' . $ashbsb_notes );
ashbsb_check( false === strpos( $ashbsb_notes, 'pending_cancel' ), 'no stored codes in the note' );

echo "OK review-i-status-labels\n";
