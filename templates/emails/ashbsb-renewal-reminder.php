<?php
/**
 * Renewal reminder (HTML). Override by copying to yourtheme/woocommerce/emails/ashbsb-renewal-reminder.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var WC_Order $order
 * @var string   $next_date
 * @var string   $account_url
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php /* translators: %s: customer first name. */ printf( esc_html__( 'Hi %s,', 'ashbi-subscriptions' ), esc_html( $order->get_billing_first_name() ) ); ?></p>
<p><?php /* translators: %s: renewal date. */ printf( esc_html__( 'Your subscription renews on %s.', 'ashbi-subscriptions' ), '<strong>' . esc_html( $next_date ) . '</strong>' ); ?></p>
<p><?php echo esc_html( $subscription ? $subscription->terms() : __( '$20.00 every month until you cancel.', 'ashbi-subscriptions' ) ); ?></p>
<ul>
<?php foreach ( $order->get_items() as $item ) : ?>
	<?php if ( '' !== (string) $item->get_meta( '_ashbsb_frequency' ) ) : ?>
	<li><?php echo esc_html( $item->get_name() . ' × ' . $item->get_quantity() ); ?></li>
	<?php endif; ?>
<?php endforeach; ?>
</ul>
<p><?php esc_html_e( 'Want to skip, pause or cancel? You can do that from your account before the renewal date.', 'ashbi-subscriptions' ); ?> <a href="<?php echo esc_url( $account_url ); ?>"><?php esc_html_e( 'Go to my account', 'ashbi-subscriptions' ); ?></a></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
