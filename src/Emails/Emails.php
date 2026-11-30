<?php
/**
 * Registers the subscription emails and sends them at the right moments.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Email wiring.
 */
final class Emails {

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_email_classes', array( self::class, 'classes' ) );
		add_action( 'ashbsb_renewal_reminder', array( self::class, 'reminder' ) );
		add_action( 'ashbsb_status_changed', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'ashbsb_action_needed', array( self::class, 'action_needed' ) );
	}

	/**
	 * Add our email classes.
	 *
	 * @param array $emails Email objects by class name.
	 */
	public static function classes( $emails ): array {
		$emails                     = (array) $emails;
		$emails['Ashbsb_Reminder']  = new RenewalReminder();
		$emails['Ashbsb_Cancelled'] = new Cancelled();
		$emails['Ashbsb_Paused']    = new Paused();
		$emails['Ashbsb_Failed']    = new PaymentFailed();
		$emails['Ashbsb_Action']    = new ActionNeeded();
		return $emails;
	}

	/**
	 * Send the renewal reminder.
	 *
	 * @param Subscription $sub Subscription.
	 */
	public static function reminder( $sub ): void {
		self::send( 'Ashbsb_Reminder', $sub );
	}

	/**
	 * Ask the customer to approve a renewal payment.
	 *
	 * @param Subscription $sub Subscription.
	 */
	public static function action_needed( $sub ): void {
		self::send( 'Ashbsb_Action', $sub );
	}

	/**
	 * Confirm cancels and pauses to the customer.
	 *
	 * @param int    $id   Subscription ID.
	 * @param string $from Old status.
	 * @param string $to   New status.
	 */
	public static function status_changed( $id, $from, $to ): void {
		$sub = Subscription::get( (int) $id );
		if ( null === $sub ) {
			return;
		}
		if ( Status::PENDING_CANCEL === $to || ( Status::CANCELLED === $to && Status::PENDING_CANCEL !== $from ) ) {
			self::send( 'Ashbsb_Cancelled', $sub ); // A period-end cancel was already confirmed when it was requested.
		} elseif ( Status::PAUSED === $to ) {
			self::send( 'Ashbsb_Paused', $sub );
		} elseif ( Status::PAST_DUE === $to ) {
			self::send( 'Ashbsb_Failed', $sub );
		}
	}

	/**
	 * Send one of our emails.
	 *
	 * @param string $key Key in the mailer's email list.
	 * @param mixed  $sub Subscription.
	 */
	private static function send( string $key, $sub ): void {
		if ( ! $sub instanceof Subscription || ! function_exists( 'WC' ) ) {
			return;
		}
		$emails = WC()->mailer()->get_emails();
		if ( isset( $emails[ $key ] ) ) {
			$emails[ $key ]->trigger( $sub );
		}
	}
}
