<?php
/**
 * Subscription payment failed (HTML). Override by copying to yourtheme/woocommerce/emails/ashbsb-payment-failed.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription|null $subscription Null in WooCommerce's email preview.
 * @var WC_Order $order
 * @var string   $pay_url
 * @var bool     $manual  True when the unpaid renewal is an invoice that was never charged.
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php /* translators: %s: customer first name. */ printf( esc_html__( 'Hi %s,', 'ashbi-subscriptions' ), esc_html( $order->get_billing_first_name() ) ); ?></p>
<?php if ( ! empty( $manual ) ) : ?>
<p><?php esc_html_e( 'The payment for your subscription is still due, so it is on hold. Nothing more will be billed until it is paid.', 'ashbi-subscriptions' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'We couldn’t take the payment for your subscription, so it is on hold. Nothing more will be charged until it is paid.', 'ashbi-subscriptions' ); ?></p>
<?php endif; ?>
<?php if ( '' !== $pay_url ) : ?>
<p><a href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Pay now to continue your subscription', 'ashbi-subscriptions' ); ?></a></p>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
