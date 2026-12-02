<?php
/**
 * What a customer can change about their own subscription from My Account.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Account;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\RenewalLock;
use Ashbi\Subscriptions\Stripe\StripeGateway;
use Ashbi\Subscriptions\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use WC_Payment_Token;
use WC_Payment_Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Every customer change goes through apply(), which checks ownership first. Returns '' or a problem to show.
 */
final class Actions {

	public const REASON      = '_ashbsb_cancel_reason';
	public const MAX_PERIODS = 3;

	/**
	 * Actions the subscription's status allows: skip, pause, resume, cancel, keep, pay, card.
	 *
	 * @param Subscription $sub Subscription.
	 * @return string[]
	 */
	public static function available( Subscription $sub ): array {
		$status = $sub->status();
		$list   = array();
		switch ( $status ) {
			case Status::ACTIVE:
				$list = array( 'skip', 'pause', 'cancel' );
				break;
			case Status::TRIAL:
				$list = array( 'cancel' );
				break;
			case Status::PAUSED:
				$list = array( 'resume', 'cancel' );
				break;
			case Status::PAST_DUE:
				$list = $sub->unpaid_renewal_id() > 0 ? array( 'pay', 'cancel' ) : array( 'cancel' );
				break;
			case Status::PENDING_CANCEL:
				$list = array( 'keep' );
				break;
		}
		if ( ! Status::is_ended( $status ) && self::is_stripe( $sub ) ) {
			$list[] = 'card';
		}
		return $list;
	}

	/**
	 * Apply a customer action.
	 *
	 * @param Subscription         $sub     Subscription.
	 * @param int                  $user_id The logged-in customer.
	 * @param string               $action  One of available().
	 * @param array<string, mixed> $input   periods (pause), reason (cancel), token (card).
	 * @return string '' when applied, else a problem.
	 */
	public static function apply( Subscription $sub, int $user_id, string $action, array $input ): string {
		$sub = Subscription::get_fresh( $sub->id() );
		if ( null === $sub || $user_id <= 0 || (int) $sub->order()->get_customer_id() !== $user_id ) {
			return __( 'You can’t change this subscription.', 'ashbi-subscriptions' );
		}
		if ( ! in_array( $action, self::available( $sub ), true ) || 'pay' === $action ) {
			return __( 'That change isn’t possible for this subscription right now.', 'ashbi-subscriptions' );
		}
		$by = __( 'by the customer', 'ashbi-subscriptions' );

		switch ( $action ) {
			case 'skip':
				$next = self::hold_next( $sub );
				if ( null === $next ) {
					return self::too_late();
				}
				$sub->set_next_payment( $sub->frequency()->next( $next, $sub->anchor_day() ) );
				RenewalLock::release( $sub->id(), $next );
				$sub->order()->add_order_note(
					/* translators: %s: skipped date. */
					sprintf( __( 'Customer skipped the order due %s.', 'ashbi-subscriptions' ), (string) wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() ) )
				);
				return '';

			case 'pause':
				$periods = isset( $input['periods'] ) ? (int) $input['periods'] : 0;
				if ( $periods < 1 || $periods > self::MAX_PERIODS ) {
					return __( 'Choose a pause of 1 to 3 orders.', 'ashbi-subscriptions' );
				}
				$next = self::hold_next( $sub );
				if ( null === $next ) {
					return self::too_late();
				}
				$until = $next;
				for ( $i = 0; $i < $periods; $i++ ) {
					$until = $sub->frequency()->next( $until, $sub->anchor_day() );
				}
				$sub->set_pause_until( $until ); // Before the move, so the pause always has its end date.
				$moved = (bool) Subscription::get_fresh( $sub->id() )?->move_to( Status::PAUSED, $by );
				if ( ! $moved ) {
					Subscription::get_fresh( $sub->id() )?->set_pause_until( null );
				}
				RenewalLock::release( $sub->id(), $next );
				return $moved ? '' : self::busy();

			case 'resume':
				// The date moves first (so nothing is queued for the past); the pause end date is only cleared once
				// the move succeeds, so a busy refusal still leaves the automatic restart in place.
				$now  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				$next = $sub->next_payment();
				if ( null === $next || $next <= $now ) {
					$sub->set_next_payment( $sub->frequency()->next( $now, $sub->anchor_day() ) );
				}
				if ( ! Subscription::get_fresh( $sub->id() )?->move_to( Status::ACTIVE, $by ) ) {
					return self::busy();
				}
				Subscription::get_fresh( $sub->id() )?->set_pause_until( null );
				return '';

			case 'cancel':
				$reason = isset( $input['reason'] ) && is_string( $input['reason'] ) ? trim( sanitize_textarea_field( wp_strip_all_tags( $input['reason'] ) ) ) : '';
				$reason = mb_substr( $reason, 0, 500 );
				// The reason stays in its own meta (covered by WooCommerce's personal data eraser), not in the note,
				// and is only kept once the cancel went through.
				$note = '' !== $reason ? __( 'by the customer — reason given (see the Subscription box)', 'ashbi-subscriptions' ) : $by;
				if ( ! Subscription::get_fresh( $sub->id() )?->move_to( Status::PENDING_CANCEL, $note ) ) {
					return self::busy();
				}
				if ( '' !== $reason ) {
					$order = Subscription::get_fresh( $sub->id() )->order();
					$order->update_meta_data( self::REASON, $reason );
					$order->save();
				}
				return '';

			case 'keep':
				return $sub->move_to( self::undo_cancel_target( $sub ), $by ) ? '' : self::busy();

			case 'card':
				return self::change_card( $sub, $user_id, isset( $input['token'] ) ? (int) $input['token'] : 0 );
		}
		return __( 'That change isn’t possible for this subscription right now.', 'ashbi-subscriptions' );
	}

	/**
	 * Where undoing a cancel goes back to: still unpaid → past due; a pause still running → paused;
	 * a trial still running → trial; otherwise active.
	 *
	 * @param Subscription $sub A pending-cancel subscription.
	 */
	public static function undo_cancel_target( Subscription $sub ): string {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		if ( $sub->unpaid_renewal_id() > 0 ) {
			return Status::PAST_DUE;
		}
		if ( null !== $sub->pause_until() && $sub->pause_until() > $now ) {
			return Status::PAUSED;
		}
		if ( null !== $sub->trial_end() && $sub->trial_end() > $now ) {
			return Status::TRIAL;
		}
		return Status::ACTIVE;
	}

	/**
	 * The customer's saved Stripe cards.
	 *
	 * @param int $user_id Customer.
	 * @return WC_Payment_Token[]
	 */
	public static function cards( int $user_id ): array {
		return array_values(
			array_filter(
				WC_Payment_Tokens::get_customer_tokens( $user_id, 'stripe' ),
				static fn( $t ): bool => self::is_card( $t )
			)
		);
	}

	/**
	 * Whether a token is a saved card from Stripe's card gateway (bank debits and wallets need their own mandates).
	 *
	 * @param mixed $token Payment token.
	 */
	private static function is_card( $token ): bool {
		return $token instanceof \WC_Payment_Token_CC && 'stripe' === $token->get_gateway_id();
	}

	/**
	 * Point renewals at another of the customer's saved Stripe cards (IDs only).
	 *
	 * @param Subscription $sub      Subscription.
	 * @param int          $user_id  Customer.
	 * @param int          $token_id Payment token ID.
	 */
	private static function change_card( Subscription $sub, int $user_id, int $token_id ): string {
		$token = $token_id > 0 ? WC_Payment_Tokens::get( $token_id ) : null;
		if ( ! self::is_card( $token ) || (int) $token->get_user_id() !== $user_id || ! class_exists( 'WC_Stripe_Order_Helper' ) ) {
			return __( 'Choose one of your saved cards.', 'ashbi-subscriptions' );
		}
		$order = $sub->order();
		\WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $order, (string) $token->get_token() );
		// A mandate belongs to the old payment method; sending it with the new card would be declined.
		$order->delete_meta_data( '_stripe_mandate_id' );
		// Started on a Stripe bank method (SEPA, ACSS…): renewals now go through Stripe's card gateway.
		if ( 'stripe' !== $order->get_payment_method() && StripeGateway::available( 'stripe' ) ) {
			$gateways = WC()->payment_gateways()->payment_gateways();
			$order->set_payment_method( 'stripe' );
			$order->set_payment_method_title( isset( $gateways['stripe'] ) ? (string) $gateways['stripe']->get_title() : __( 'Card', 'ashbi-subscriptions' ) );
		}
		$order->save();
		$order->add_order_note( __( 'Customer changed the card for renewals.', 'ashbi-subscriptions' ) );
		return '';
	}

	/**
	 * Claim the next billing date (so no renewal can start for it while the customer's change is written),
	 * if it's still in the future and nobody has claimed it. The caller releases it after writing.
	 *
	 * @param Subscription $sub Subscription.
	 */
	private static function hold_next( Subscription $sub ): ?DateTimeImmutable {
		$next = $sub->next_payment();
		if ( null === $next || $next <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) || ! RenewalLock::take( $sub->id(), $next ) ) {
			return null;
		}
		return $next;
	}

	/**
	 * Whether renewals for this subscription are charged through Stripe.
	 *
	 * @param Subscription $sub Subscription.
	 */
	private static function is_stripe( Subscription $sub ): bool {
		return StripeGateway::available( (string) $sub->order()->get_payment_method() );
	}

	/**
	 * Message: the next order is already being prepared.
	 */
	private static function too_late(): string {
		return __( 'Your next order is already being prepared, so it can’t be changed now.', 'ashbi-subscriptions' );
	}

	/**
	 * Message: another change is in progress.
	 */
	private static function busy(): string {
		return __( 'Something else is updating this subscription. Please try again in a moment.', 'ashbi-subscriptions' );
	}
}
