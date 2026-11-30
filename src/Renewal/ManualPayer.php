<?php
/**
 * Manual renewal: the customer pays the pending renewal order from WooCommerce's invoice email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Subscription;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Works with any payment method: nothing is charged automatically.
 */
final class ManualPayer implements Payer {

	/**
	 * Send WooCommerce's own customer invoice email with the pay link.
	 *
	 * @param WC_Order     $renewal Renewal order.
	 * @param Subscription $sub     Its subscription.
	 */
	public function pay( WC_Order $renewal, Subscription $sub ): void {
		$mailer = function_exists( 'WC' ) ? WC()->mailer() : null;
		$emails = $mailer ? $mailer->get_emails() : array();
		if ( isset( $emails['WC_Email_Customer_Invoice'] ) ) {
			$emails['WC_Email_Customer_Invoice']->trigger( $renewal->get_id(), $renewal );
		}
		$renewal->add_order_note( __( 'Renewal: payment requested from the customer by email.', 'ashbi-subscriptions' ) );
	}
}
