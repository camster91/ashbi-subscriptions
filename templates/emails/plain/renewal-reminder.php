<?php
/**
 * Renewal reminder (plain text).
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var WC_Order $order
 * @var string   $next_date
 * @var string   $account_url
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'ashbi-subscriptions' ), $order->get_billing_first_name() ) ) . "\n\n";
/* translators: %s: renewal date. */
echo esc_html( sprintf( __( 'Your subscription renews on %s.', 'ashbi-subscriptions' ), $next_date ) ) . "\n";
echo esc_html( $subscription ? $subscription->terms() : __( '$20.00 every month until you cancel.', 'ashbi-subscriptions' ) ) . "\n\n";
echo esc_html__( 'Want to skip, pause or cancel? You can do that from your account before the renewal date.', 'ashbi-subscriptions' ) . "\n";
echo esc_url_raw( $account_url ) . "\n\n";
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
