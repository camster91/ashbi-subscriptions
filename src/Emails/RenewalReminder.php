<?php
/**
 * Subscription renewal reminder email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer before each subscription renewal.
 */
final class RenewalReminder extends EmailBase {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_renewal_reminder', __( 'Subscription renewal reminder', 'ashbi-subscriptions' ), __( 'Sent to the customer before each subscription renewal.', 'ashbi-subscriptions' ), 'renewal-reminder' );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your {site_title} subscription renews soon', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your subscription renews soon', 'ashbi-subscriptions' );
	}
}
