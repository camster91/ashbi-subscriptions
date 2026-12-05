<?php
/**
 * Subscription payment failed email.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

use Ashbi\Subscriptions\Renewal\ManualPayer;
use Ashbi\Subscriptions\Renewal\Retries;
use Ashbi\Subscriptions\Subscription;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Sent to the customer when a renewal payment failed and the subscription is on hold until it is paid.
 * When the renewal was an invoice the customer pays themselves (nothing was charged), the wording says the
 * payment is still due instead of "we couldn't take it".
 */
final class PaymentFailed extends EmailBase {

	/**
	 * Whether the unpaid renewal is an invoice that was never charged.
	 *
	 * @var bool
	 */
	private bool $invoice_only = false;

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->setup( 'ashbsb_payment_failed', __( 'Subscription payment failed', 'ashbi-subscriptions' ), __( 'Sent to the customer when a renewal payment failed and the subscription is on hold until it is paid.', 'ashbi-subscriptions' ), 'payment-failed' );
	}

	/**
	 * Send it, choosing the wording for an unpaid invoice or a declined charge.
	 *
	 * @param Subscription $sub Subscription.
	 */
	public function trigger( $sub ): void {
		$this->invoice_only = $sub instanceof Subscription && self::is_invoice( $sub );
		parent::trigger( $sub );
		$this->invoice_only = false;
	}

	/**
	 * Whether the subscription's unpaid renewal was invoiced and never charged.
	 *
	 * @param Subscription $sub Subscription.
	 */
	private static function is_invoice( Subscription $sub ): bool {
		$id    = $sub->unpaid_renewal_id();
		$order = $id > 0 ? wc_get_order( $id ) : false;
		return $order instanceof WC_Order && $order->meta_exists( ManualPayer::INVOICED ) && ! $order->meta_exists( Retries::FIRST_FAILURE );
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return $this->invoice_only
			? __( 'Your {site_title} subscription payment is still due', 'ashbi-subscriptions' )
			: __( 'Payment needed for your {site_title} subscription', 'ashbi-subscriptions' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return $this->invoice_only
			? __( 'Your subscription payment is still due', 'ashbi-subscriptions' )
			: __( 'We couldn’t take your subscription payment', 'ashbi-subscriptions' );
	}

	/**
	 * Template variables, plus whether this is an unpaid invoice ($manual).
	 *
	 * @param bool $plain Plain text.
	 */
	protected function template_args( bool $plain ): array {
		return array_merge( parent::template_args( $plain ), array( 'manual' => $this->invoice_only ) );
	}
}
