<?php
/**
 * My Account → Subscriptions list. Override by copying to yourtheme/woocommerce/myaccount/ashbsb-subscriptions.php.
 *
 * @package AshbiSubscriptions
 * @var \Ashbi\Subscriptions\Subscription[] $subscriptions
 */

use Ashbi\Subscriptions\Account\Endpoint;
use Ashbi\Subscriptions\Admin\OrdersList;

defined( 'ABSPATH' ) || exit;

if ( empty( $subscriptions ) ) : ?>
	<p class="woocommerce-info"><?php esc_html_e( 'You don’t have any subscriptions yet.', 'ashbi-subscriptions' ); ?></p>
	<?php
	return;
endif;
?>
<table class="woocommerce-orders-table shop_table shop_table_responsive ashbsb-subscriptions">
	<thead>
		<tr>
			<th scope="col"><?php esc_html_e( 'Subscription', 'ashbi-subscriptions' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Status', 'ashbi-subscriptions' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Next order', 'ashbi-subscriptions' ); ?></th>
			<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'ashbi-subscriptions' ); ?></span></th>
		</tr>
	</thead>
	<tbody>
	<?php foreach ( $subscriptions as $sub ) : ?>
		<?php $next = $sub->next_payment(); ?>
		<tr>
			<td data-title="<?php esc_attr_e( 'Subscription', 'ashbi-subscriptions' ); ?>">#<?php echo esc_html( (string) $sub->order()->get_order_number() ); ?></td>
			<td data-title="<?php esc_attr_e( 'Status', 'ashbi-subscriptions' ); ?>"><?php echo esc_html( OrdersList::label( $sub->status() ) ); ?></td>
			<td data-title="<?php esc_attr_e( 'Next order', 'ashbi-subscriptions' ); ?>"><?php echo null !== $next && in_array( $sub->status(), array( 'active', 'trial' ), true ) ? esc_html( (string) wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() ) ) : '&mdash;'; ?></td>
			<td><a class="woocommerce-button button view" href="<?php echo esc_url( Endpoint::url( $sub->id() ) ); ?>"><?php esc_html_e( 'View', 'ashbi-subscriptions' ); ?></a></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
