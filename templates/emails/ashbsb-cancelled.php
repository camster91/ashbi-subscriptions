<?php
/**
 * Subscription cancelled (HTML). Override by copying to yourtheme/woocommerce/emails/ashbsb-cancelled.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var WC_Order $order
 * @var string   $next_date
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php /* translators: %s: customer first name. */ printf( esc_html__( 'Hi %s,', 'ashbi-subscriptions' ), esc_html( $order->get_billing_first_name() ) ); ?></p>
<?php if ( $subscription && 'pending_cancel' === $subscription->status() && '' !== $next_date ) : ?>
<p><?php /* translators: %s: last day of the paid period. */ printf( esc_html__( 'Your subscription is cancelled. It stays active until %s, and you won’t be charged again.', 'ashbi-subscriptions' ), '<strong>' . esc_html( $next_date ) . '</strong>' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'Your subscription is cancelled. You won’t be charged again.', 'ashbi-subscriptions' ); ?></p>
<?php endif; ?>
<p><?php /* translators: %s: order number. */ printf( esc_html__( 'Reference: order #%s', 'ashbi-subscriptions' ), esc_html( (string) $order->get_order_number() ) ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
