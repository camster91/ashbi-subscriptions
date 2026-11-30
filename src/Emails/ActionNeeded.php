<?php
/**
 * Subscription payment needs approval email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer when their bank asks them to approve a renewal payment.
 */
final class ActionNeeded extends EmailBase {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_action_needed', __( 'Subscription payment needs approval', 'ashbi-subscriptions' ), __( 'Sent to the customer when their bank asks them to approve a renewal payment.', 'ashbi-subscriptions' ), 'action-needed' );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Please approve your {site_title} subscription payment', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Please approve your subscription payment', 'ashbi-subscriptions' );
	}
}
