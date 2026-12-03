<?php
/**
 * Automatic renewal payment (saved card).
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Stripe\Charger;
use Ashbi\Subscriptions\Subscription;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Charges the renewal and acts on the outcome: paid (nothing more), approval needed (pay link to the customer),
 * delayed by the bank (wait), declined (handed to retries).
 */
final class AutoPayer implements Payer {

	/**
	 * Use a charger.
	 *
	 * @param Charger $charger Charger.
	 */
	public function __construct( private Charger $charger ) {}

	/**
	 * The charger in use (retries charge again through it).
	 */
	public function charger(): Charger {
		return $this->charger;
	}

	/**
	 * Charge the renewal.
	 *
	 * @param WC_Order     $renewal Renewal order.
	 * @param Subscription $sub     Its subscription.
	 */
	public function pay( WC_Order $renewal, Subscription $sub ): void {
		self::handle( $this->charger->charge( $renewal ), $renewal, $sub );
	}

	/**
	 * Act on a charge outcome.
	 *
	 * @param string       $outcome Charger outcome.
	 * @param WC_Order     $renewal Renewal order.
	 * @param Subscription $sub     Subscription.
	 */
	public static function handle( string $outcome, WC_Order $renewal, Subscription $sub ): void {
		switch ( $outcome ) {
			case Charger::BUSY:
				return; // Retries::run tries again later.
			case Charger::SKIPPED:
				return; // Nothing to charge any more (renewal no longer unpaid, or subscription ended).
			case Charger::PAID:
				return; // PaymentEvents takes it from here.
			case Charger::ACTION_NEEDED:
				$renewal->add_order_note( __( 'Renewal: the bank asked the customer to approve this payment; the pay link was emailed.', 'ashbi-subscriptions' ) );
				do_action( 'ashbsb_action_needed', $sub, $renewal );
				return;
			case Charger::PENDING:
				$renewal->add_order_note( __( 'Renewal: the bank will complete this payment later.', 'ashbi-subscriptions' ) );
				return;
			default:
				do_action( 'ashbsb_renewal_failed', $renewal, $sub );
		}
	}
}
