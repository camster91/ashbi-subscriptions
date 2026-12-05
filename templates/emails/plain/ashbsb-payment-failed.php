<?php
/**
 * Subscription payment failed (plain text).
 *
 * @package AshbiSubscriptions
 * @var WC_Order $order
 * @var string   $pay_url
 * @var bool     $manual  True when the unpaid renewal is an invoice that was never charged.
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'ashbi-subscriptions' ), $order->get_billing_first_name() ) ) . "\n\n";
echo ( ! empty( $manual )
	? esc_html__( 'The payment for your subscription is still due, so it is on hold. Nothing more will be billed until it is paid.', 'ashbi-subscriptions' )
	: esc_html__( 'We couldn’t take the payment for your subscription, so it is on hold. Nothing more will be charged until it is paid.', 'ashbi-subscriptions' ) ) . "\n";
if ( '' !== $pay_url ) {
	echo esc_html__( 'Pay now to continue your subscription:', 'ashbi-subscriptions' ) . ' ' . esc_url_raw( $pay_url ) . "\n\n";
}
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
