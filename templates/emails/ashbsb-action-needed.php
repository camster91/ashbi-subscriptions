<?php
/**
 * Subscription payment needs approval (HTML). Override by copying to yourtheme/woocommerce/emails/ashbsb-action-needed.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription|null $subscription Null in WooCommerce's email preview.
 * @var WC_Order $order
 * @var string   $pay_url
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php /* translators: %s: customer first name. */ printf( esc_html__( 'Hi %s,', 'ashbi-subscriptions' ), esc_html( $order->get_billing_first_name() ) ); ?></p>
<p><?php esc_html_e( 'Your bank asked you to approve this subscription payment. It isn’t taken until you approve it.', 'ashbi-subscriptions' ); ?></p>
<?php if ( '' !== $pay_url ) : ?>
<p><a href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Approve the payment', 'ashbi-subscriptions' ); ?></a></p>
<?php endif; ?>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
