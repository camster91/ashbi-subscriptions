<?php
/**
 * Subscription cancelled (plain text).
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var WC_Order $order
 * @var string   $next_date
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'ashbi-subscriptions' ), $order->get_billing_first_name() ) ) . "\n\n";
if ( $subscription && 'pending_cancel' === $subscription->status() && '' !== $next_date ) {
	/* translators: %s: last day of the paid period. */
	echo esc_html( sprintf( __( 'Your subscription is cancelled. It stays active until %s, and you won’t be charged again.', 'ashbi-subscriptions' ), $next_date ) ) . "\n";
} else {
	echo esc_html__( 'Your subscription is cancelled. You won’t be charged again.', 'ashbi-subscriptions' ) . "\n";
}
/* translators: %s: order number. */
echo esc_html( sprintf( __( 'Reference: order #%s', 'ashbi-subscriptions' ), (string) $order->get_order_number() ) ) . "\n\n";
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
