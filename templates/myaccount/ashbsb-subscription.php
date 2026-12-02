<?php
/**
 * My Account → one subscription. Override by copying to yourtheme/woocommerce/myaccount/ashbsb-subscription.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription $subscription
 * @var string[]           $actions  Allowed actions.
 * @var bool               $confirm  Showing the cancel confirmation.
 * @var WC_Payment_Token[] $cards    The customer's saved Stripe cards.
 * @var string             $pay_url  Pay link for an unpaid renewal, or ''.
 * @var string             $url      This page.
 */

use Ashbi\Subscriptions\Admin\OrdersList;

defined( 'ABSPATH' ) || exit;

$sub    = $subscription;
$order  = $sub->order();
$fmt    = (string) get_option( 'date_format' );
$next   = $sub->next_payment();
$until  = $sub->pause_until();
$status = $sub->status();
$form   = static function ( string $action, string $label, string $extra = '', string $class = '' ) use ( $sub, $url ): void {
	?>
	<form method="post" action="<?php echo esc_url( $url ); ?>" class="ashbsb-action <?php echo esc_attr( $class ); ?>">
		<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts below. ?>
		<input type="hidden" name="ashbsb_sub" value="<?php echo esc_attr( (string) $sub->id() ); ?>" />
		<input type="hidden" name="ashbsb_nonce" value="<?php echo esc_attr( wp_create_nonce( 'ashbsb_account_' . $sub->id() ) ); ?>" />
		<button type="submit" class="button ashbsb-button<?php echo 'cancel' === $action ? ' is-quiet' : ''; ?>" name="ashbsb_action" value="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};
?>
<section class="ashbsb-subscription">
	<table class="shop_table ashbsb-details">
		<tbody>
			<tr><th scope="row"><?php esc_html_e( 'Status', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( OrdersList::label( $status ) ); ?></td></tr>
			<?php if ( null !== $next && in_array( $status, array( 'active', 'trial' ), true ) ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Next order', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( (string) wp_date( $fmt, $next->getTimestamp() ) ); ?></td></tr>
			<?php elseif ( null !== $next && 'pending_cancel' === $status ) : ?>
				<?php $ashbsb_was_on = in_array( \Ashbi\Subscriptions\Account\Actions::undo_cancel_target( $sub ), array( 'active', 'trial' ), true ); ?>
				<tr><th scope="row"><?php echo $ashbsb_was_on ? esc_html__( 'Active until', 'ashbi-subscriptions' ) : esc_html__( 'Ends', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( (string) wp_date( $fmt, $next->getTimestamp() ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( 'paused' === $status && null !== $until ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Restarts', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( (string) wp_date( $fmt, $until->getTimestamp() ) ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'Items', 'ashbi-subscriptions' ); ?></th><td>
				<?php
				$names = array();
				foreach ( $order->get_items() as $item ) {
					$names[] = $item->get_name() . ' × ' . $item->get_quantity();
				}
				echo esc_html( implode( ', ', $names ) );
				?>
			</td></tr>
			<?php if ( '' !== $sub->terms() ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Plan', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( $sub->terms() ); ?></td></tr>
			<?php endif; ?>
			<?php if ( $order->get_formatted_shipping_address() ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Shipping to', 'ashbi-subscriptions' ); ?></th><td><?php echo wp_kses_post( $order->get_formatted_shipping_address() ); ?></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php esc_html_e( 'Payment', 'ashbi-subscriptions' ); ?></th><td><?php echo esc_html( $order->get_payment_method_title() ); ?></td></tr>
		</tbody>
	</table>

	<?php if ( in_array( 'pay', $actions, true ) && '' !== $pay_url ) : ?>
		<p class="woocommerce-error ashbsb-past-due"><?php esc_html_e( 'Your last payment didn’t go through, so your subscription is on hold.', 'ashbi-subscriptions' ); ?>
			<a class="button ashbsb-button" href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Pay now', 'ashbi-subscriptions' ); ?></a></p>
	<?php endif; ?>

	<?php if ( $confirm && in_array( 'cancel', $actions, true ) ) : ?>
		<h3><?php esc_html_e( 'Cancel your subscription?', 'ashbi-subscriptions' ); ?></h3>
		<p>
			<?php
			if ( null !== $next && in_array( $status, array( 'active', 'trial' ), true ) ) {
				/* translators: %s: date. */
				printf( esc_html__( 'You won’t be charged again. It stays active until %s.', 'ashbi-subscriptions' ), esc_html( (string) wp_date( $fmt, $next->getTimestamp() ) ) );
			} else {
				esc_html_e( 'You won’t be charged again.', 'ashbi-subscriptions' );
			}
			?>
		</p>
		<?php
		$reason = '<p><label for="ashbsb_reason">' . esc_html__( 'Anything we could do better? (optional)', 'ashbi-subscriptions' ) . '</label><textarea id="ashbsb_reason" name="ashbsb_reason" rows="3" maxlength="500"></textarea></p><input type="hidden" name="ashbsb_step" value="final" />';
		$form( 'cancel', __( 'Yes, cancel', 'ashbi-subscriptions' ), $reason, 'ashbsb-cancel' );
		?>
		<p><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'No, keep my subscription', 'ashbi-subscriptions' ); ?></a></p>
	<?php else : ?>
		<div class="ashbsb-actions">
			<?php
			if ( in_array( 'skip', $actions, true ) ) {
				$form( 'skip', __( 'Skip next order', 'ashbi-subscriptions' ) );
			}
			if ( in_array( 'pause', $actions, true ) ) {
				$opts = '';
				for ( $i = 1; $i <= 3; $i++ ) {
					/* translators: %d: number of orders. */
					$opts .= '<option value="' . esc_attr( (string) $i ) . '">' . esc_html( sprintf( _n( '%d order', '%d orders', $i, 'ashbi-subscriptions' ), $i ) ) . '</option>';
				}
				$form( 'pause', __( 'Pause', 'ashbi-subscriptions' ), '<label for="ashbsb_periods">' . esc_html__( 'Pause for', 'ashbi-subscriptions' ) . '</label> <select id="ashbsb_periods" name="ashbsb_periods">' . $opts . '</select>' );
			}
			if ( in_array( 'resume', $actions, true ) ) {
				$form( 'resume', __( 'Resume now', 'ashbi-subscriptions' ) );
			}
			if ( in_array( 'keep', $actions, true ) ) {
				$form( 'keep', __( 'Keep my subscription', 'ashbi-subscriptions' ) );
			}
			if ( in_array( 'cancel', $actions, true ) ) :
				?>
				<a class="button ashbsb-button is-quiet ashbsb-cancel-link" href="<?php echo esc_url( add_query_arg( 'ashbsb_confirm', 'cancel', $url ) ); ?>"><?php esc_html_e( 'Cancel subscription', 'ashbi-subscriptions' ); ?></a>
			<?php endif; ?>
		</div>

		<?php if ( in_array( 'card', $actions, true ) ) : ?>
			<h3><?php esc_html_e( 'Card for future orders', 'ashbi-subscriptions' ); ?></h3>
			<?php
			if ( array() !== $cards ) {
				$opts = '';
				foreach ( $cards as $card ) {
					$ashbsb_in_use = class_exists( 'WC_Stripe_Order_Helper' ) && (string) \WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $order ) === (string) $card->get_token();
					$opts         .= '<option value="' . esc_attr( (string) $card->get_id() ) . '"' . ( $ashbsb_in_use ? ' selected' : '' ) . '>' . esc_html( wp_strip_all_tags( $card->get_display_name() ) ) . ( $ashbsb_in_use ? ' ' . esc_html__( '(in use)', 'ashbi-subscriptions' ) : '' ) . '</option>';
				}
				$form( 'card', __( 'Use this card', 'ashbi-subscriptions' ), '<label for="ashbsb_token">' . esc_html__( 'Saved card', 'ashbi-subscriptions' ) . '</label> <select id="ashbsb_token" name="ashbsb_token">' . $opts . '</select>' );
			}
			?>
			<p><a href="<?php echo esc_url( wc_get_endpoint_url( 'add-payment-method', '', wc_get_page_permalink( 'myaccount' ) ) ); ?>"><?php esc_html_e( 'Add a new card', 'ashbi-subscriptions' ); ?></a></p>
		<?php endif; ?>
	<?php endif; ?>
</section>
