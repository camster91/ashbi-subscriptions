<?php
/**
 * Subscription paused (plain text).
 *
 * @package AshbiSubscriptions
 * @var WC_Order $order
 * @var string   $pause_until_date
 * @var string   $account_url
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'ashbi-subscriptions' ), $order->get_billing_first_name() ) ) . "\n\n";
if ( '' !== $pause_until_date ) {
	/* translators: %s: date the subscription starts again. */
	echo esc_html( sprintf( __( 'Your subscription is paused. It starts again on %s.', 'ashbi-subscriptions' ), $pause_until_date ) ) . "\n";
} else {
	echo esc_html__( 'Your subscription is paused. You won’t be charged until it is resumed.', 'ashbi-subscriptions' ) . "\n";
}
echo esc_url_raw( $account_url ) . "\n\n";
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
