<?php
/**
 * Subscription payment needs approval (plain text).
 *
 * @package AshbiSubscriptions
 * @var WC_Order $order
 * @var string   $pay_url
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'ashbi-subscriptions' ), $order->get_billing_first_name() ) ) . "\n\n";
echo esc_html__( 'Your bank asked you to approve this subscription payment. It isn’t taken until you approve it.', 'ashbi-subscriptions' ) . "\n";
if ( '' !== $pay_url ) {
	echo esc_html__( 'Approve the payment:', 'ashbi-subscriptions' ) . ' ' . esc_url_raw( $pay_url ) . "\n\n";
}
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
