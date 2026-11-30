<?php
/**
 * Subscription paused email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer when their subscription is paused.
 */
final class Paused extends EmailBase {

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_paused', __( 'Subscription paused', 'ashbi-subscriptions' ), __( 'Sent to the customer when their subscription is paused.', 'ashbi-subscriptions' ), 'paused' );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your {site_title} subscription is paused', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your subscription is paused', 'ashbi-subscriptions' );
	}
}
