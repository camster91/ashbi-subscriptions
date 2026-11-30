<?php
/**
 * Subscription cancelled email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer when their subscription is cancelled, or set to end at the close of the paid period.
 */
final class Cancelled extends EmailBase {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_cancelled', __( 'Subscription cancelled', 'ashbi-subscriptions' ), __( 'Sent to the customer when their subscription is cancelled, or set to end at the close of the paid period.', 'ashbi-subscriptions' ), 'cancelled' );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your {site_title} subscription is cancelled', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your subscription is cancelled', 'ashbi-subscriptions' );
	}
}
