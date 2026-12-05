<?php
/**
 * Subscription paused (HTML). Override by copying to yourtheme/woocommerce/emails/ashbsb-paused.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var WC_Order $order
 * @var string   $pause_until_date
 * @var string   $account_url
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php /* translators: %s: customer first name. */ printf( esc_html__( 'Hi %s,', 'ashbi-subscriptions' ), esc_html( $order->get_billing_first_name() ) ); ?></p>
<?php if ( '' !== $pause_until_date ) : ?>
<p><?php /* translators: %s: date the subscription starts again. */ printf( esc_html__( 'Your subscription is paused. It starts again on %s.', 'ashbi-subscriptions' ), '<strong>' . esc_html( $pause_until_date ) . '</strong>' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'Your subscription is paused. You won’t be charged until it is resumed.', 'ashbi-subscriptions' ); ?></p>
<?php endif; ?>
<p><a href="<?php echo esc_url( $account_url ); ?>"><?php esc_html_e( 'Go to my account', 'ashbi-subscriptions' ); ?></a></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
