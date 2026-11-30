<?php
/**
 * Subscription payment failed email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer when a renewal payment failed and the subscription is on hold until it is paid.
 */
final class PaymentFailed extends EmailBase {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_payment_failed', __( 'Subscription payment failed', 'ashbi-subscriptions' ), __( 'Sent to the customer when a renewal payment failed and the subscription is on hold until it is paid.', 'ashbi-subscriptions' ), 'payment-failed' );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Payment needed for your {site_title} subscription', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'We couldn’t take your subscription payment', 'ashbi-subscriptions' );
	}
}
