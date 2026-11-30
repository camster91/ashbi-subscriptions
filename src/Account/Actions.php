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
				$next = self::open_next( $sub );
				if ( null === $next ) {
					return self::too_late();
				}
				$sub->set_next_payment( $sub->frequency()->next( $next, $sub->anchor_day() ) );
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
				$next = self::open_next( $sub );
				if ( null === $next ) {
					return self::too_late();
				}
				$until = $next;
				for ( $i = 0; $i < $periods; $i++ ) {
					$until = $sub->frequency()->next( $until, $sub->anchor_day() );
				}
				$sub->set_pause_until( $until ); // Before the move, so the pause always has its end date.
				if ( ! Subscription::get_fresh( $sub->id() )?->move_to( Status::PAUSED, $by ) ) {
					Subscription::get_fresh( $sub->id() )?->set_pause_until( null );
					return self::busy();
				}
				return '';

			case 'resume':
				$sub->set_pause_until( null );
				$now  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				$next = $sub->next_payment();
				if ( null === $next || $next <= $now ) {
					$sub->set_next_payment( $sub->frequency()->next( $now, $sub->anchor_day() ) );
				}
				return Subscription::get_fresh( $sub->id() )?->move_to( Status::ACTIVE, $by ) ? '' : self::busy();

			case 'cancel':
				$reason = isset( $input['reason'] ) && is_string( $input['reason'] ) ? trim( sanitize_textarea_field( wp_strip_all_tags( $input['reason'] ) ) ) : '';
				$reason = mb_substr( $reason, 0, 500 );
				$order  = $sub->order();
				if ( '' !== $reason ) {
					$order->update_meta_data( self::REASON, $reason );
					$order->save();
				}
				/* translators: %s: the customer's reason. */
				$note = '' !== $reason ? $by . ' — ' . sprintf( __( 'reason: %s', 'ashbi-subscriptions' ), $reason ) : $by;
				return Subscription::get_fresh( $sub->id() )?->move_to( Status::PENDING_CANCEL, $note ) ? '' : self::busy();

			case 'keep':
				return $sub->move_to( Status::ACTIVE, $by ) ? '' : self::busy();

			case 'card':
				return self::change_card( $sub, $user_id, isset( $input['token'] ) ? (int) $input['token'] : 0 );
		}
		return __( 'That change isn’t possible for this subscription right now.', 'ashbi-subscriptions' );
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
				WC_Payment_Tokens::get_customer_tokens( $user_id ),
				static fn( $t ): bool => $t instanceof WC_Payment_Token && StripeGateway::is_stripe( (string) $t->get_gateway_id() )
			)
		);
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
		if ( ! $token instanceof WC_Payment_Token || (int) $token->get_user_id() !== $user_id || ! StripeGateway::is_stripe( (string) $token->get_gateway_id() ) || ! class_exists( 'WC_Stripe_Order_Helper' ) ) {
			return __( 'Choose one of your saved cards.', 'ashbi-subscriptions' );
		}
		$order = $sub->order();
		\WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $order, (string) $token->get_token() );
		$order->save();
		$order->add_order_note( __( 'Customer changed the card for renewals.', 'ashbi-subscriptions' ) );
		return '';
	}

	/**
	 * The next billing date, if it's still in the future and no renewal for it has been started.
	 *
	 * @param Subscription $sub Subscription.
	 */
	private static function open_next( Subscription $sub ): ?DateTimeImmutable {
		$next = $sub->next_payment();
		if ( null === $next || $next <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) || RenewalLock::claimed( $sub->id(), $next ) ) {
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
