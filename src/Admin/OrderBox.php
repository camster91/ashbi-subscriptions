<?php
/**
 * The "Subscription" box on an order: shows the subscription and lets a shop manager change it.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Admin;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\RenewalLock;
use Ashbi\Subscriptions\Subscription;
use Ashbi\Subscriptions\Terms;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Order screen box. Every change goes through Subscription, so status rules and locks always apply.
 */
final class OrderBox {

	/**
	 * Admin actions and the status each one moves to.
	 */
	private const ACTIONS = array(
		'pause'      => Status::PAUSED,
		'resume'     => Status::ACTIVE,
		'cancel_end' => Status::PENDING_CANCEL,
		'cancel_now' => Status::CANCELLED,
	);

	/**
	 * Wire the hooks for the HPOS and the classic order screens.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save' ), 60 );
	}

	/**
	 * Register the box on the order edit screen.
	 */
	public static function add(): void {
		$screens = array_unique( array( function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order', 'shop_order', 'woocommerce_page_wc-orders' ) );
		foreach ( $screens as $screen ) {
			add_meta_box( 'ashbsb-subscription', __( 'Subscription', 'ashbi-subscriptions' ), array( self::class, 'render' ), $screen, 'side', 'high' );
		}
	}

	/**
	 * Box callback. Receives a WC_Order (HPOS) or a WP_Post (classic).
	 *
	 * @param mixed $post_or_order Object being edited.
	 */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( isset( $post_or_order->ID ) ? (int) $post_or_order->ID : 0 );
		if ( $order instanceof WC_Order ) {
			$html = self::html( $order );
			echo '' !== $html ? $html : esc_html__( 'This order is not a subscription.', 'ashbi-subscriptions' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes every value.
		}
	}

	/**
	 * The box contents. Every value is escaped here.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function html( WC_Order $order ): string {
		$parent_id = (int) $order->get_meta( Subscription::PARENT );
		if ( $parent_id > 0 ) {
			$parent = wc_get_order( $parent_id );
			$label  = sprintf(
				/* translators: %d: parent order number. */
				__( 'Renewal of #%d', 'ashbi-subscriptions' ),
				$parent_id
			);
			return '<p>' . ( $parent instanceof WC_Order ? '<a href="' . esc_url( $parent->get_edit_order_url() ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . '</p>';
		}

		$sub = Subscription::get( $order->get_id() );
		if ( null === $sub ) {
			return '';
		}

		$ended  = Status::is_ended( $sub->status() );
		$charge = ! $ended && \Ashbi\Subscriptions\Renewal\Runner::payer( $sub ) instanceof \Ashbi\Subscriptions\Renewal\AutoPayer;
		$rows   = array(
			__( 'Status', 'ashbi-subscriptions' )   => OrdersList::label( $sub->status() ),
			__( 'Renews', 'ashbi-subscriptions' )   => Terms::label( $sub->frequency() ),
			__( 'Payment', 'ashbi-subscriptions' )  => $ended ? '' : ( $charge ? __( 'Card, charged automatically', 'ashbi-subscriptions' ) : __( 'Invoice email', 'ashbi-subscriptions' ) ),
			__( 'Next', 'ashbi-subscriptions' )     => self::local( $sub->next_payment() ),
			__( 'Trial ends', 'ashbi-subscriptions' ) => self::local( $sub->trial_end() ),
			__( 'Paused until', 'ashbi-subscriptions' ) => self::local( $sub->pause_until() ),
			__( 'Cancel reason', 'ashbi-subscriptions' ) => (string) $order->get_meta( \Ashbi\Subscriptions\Account\Actions::REASON ),
		);
		$out = '<dl class="ashbsb-box">';
		foreach ( $rows as $name => $value ) {
			if ( '' !== $value ) {
				$out .= '<dt>' . esc_html( $name ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
			}
		}
		$out .= '</dl>';
		if ( ! $ended && ! $charge ) {
			$code = \Ashbi\Subscriptions\Stripe\StripeGateway::renewal_reason( $sub );
			$out .= '<p class="ashbsb-box__why">' . esc_html( Readiness::reason_text( $code, $order ) );
			if ( in_array( $code, Readiness::STORE_WIDE, true ) ) {
				$out .= ' <a href="' . esc_url( Readiness::settings_url() ) . '">' . esc_html__( 'See the checklist', 'ashbi-subscriptions' ) . '</a>';
			}
			$out .= '</p>';
		}
		if ( '' !== $sub->terms() ) {
			$out .= '<p><em>' . esc_html( $sub->terms() ) . '</em></p>';
		}

		$renewals = $sub->renewal_ids();
		if ( array() !== $renewals ) {
			$links = array();
			foreach ( array_slice( $renewals, 0, 10 ) as $id ) {
				$renewal = wc_get_order( $id );
				$links[] = $renewal instanceof WC_Order ? '<a href="' . esc_url( $renewal->get_edit_order_url() ) . '">#' . esc_html( (string) $id ) . '</a>' : '#' . esc_html( (string) $id );
			}
			$out .= '<p>' . esc_html__( 'Renewals:', 'ashbi-subscriptions' ) . ' ' . implode( ', ', $links ) . '</p>';
		}

		if ( Status::is_ended( $sub->status() ) ) {
			return $out;
		}

		$labels  = array(
			'pause'      => __( 'Pause', 'ashbi-subscriptions' ),
			'resume'     => Status::PENDING_CANCEL === $sub->status() ? __( 'Keep it (undo cancel)', 'ashbi-subscriptions' ) : __( 'Resume', 'ashbi-subscriptions' ),
			'cancel_end' => __( 'Cancel at period end', 'ashbi-subscriptions' ),
			'cancel_now' => __( 'Cancel now', 'ashbi-subscriptions' ),
		);
		$options = '';
		foreach ( self::ACTIONS as $action => $to ) {
			if ( 'resume' === $action && Status::TRIAL === $sub->status() ) {
				continue; // A trial isn't paused; "resume" would silently end it.
			}
			if ( Status::can_move( $sub->status(), $to ) ) {
				$options .= '<option value="' . esc_attr( $action ) . '">' . esc_html( $labels[ $action ] ) . '</option>';
			}
		}
		$out .= wp_nonce_field( 'ashbsb_box_' . $order->get_id(), 'ashbsb_box_nonce', true, false );
		if ( '' !== $options ) {
			$out .= '<p><label for="ashbsb_action">' . esc_html__( 'Change', 'ashbi-subscriptions' ) . '</label><br><select id="ashbsb_action" name="ashbsb_action"><option value="">' . esc_html__( 'No change', 'ashbi-subscriptions' ) . '</option>' . $options . '</select></p>';
		}
		$next  = $sub->next_payment();
		$shown = null !== $next ? wp_date( 'Y-m-d', $next->getTimestamp() ) : '';
		$out  .= '<input type="hidden" name="ashbsb_next_date_shown" value="' . esc_attr( (string) $shown ) . '">';
		$out  .= '<p><label for="ashbsb_next_date">' . esc_html__( 'Next payment date', 'ashbi-subscriptions' ) . '</label><br>';
		$out  .= '<input type="date" id="ashbsb_next_date" name="ashbsb_next_date" value="' . esc_attr( (string) $shown ) . '" min="' . esc_attr( wp_date( 'Y-m-d' ) ) . '"></p>';
		$out  .= '<p class="description">' . esc_html__( 'Saved when you update the order.', 'ashbi-subscriptions' ) . '</p>';
		return $out;
	}

	/**
	 * Save handler, after WooCommerce has checked its own order nonce. Checks ours and the capability too.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function save( $order_id ): void {
		$order_id = (int) $order_id;
		$nonce    = isset( $_POST['ashbsb_box_nonce'] ) && is_string( $_POST['ashbsb_box_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['ashbsb_box_nonce'] ) ) : '';
		if ( ! current_user_can( 'edit_shop_orders' ) || ! wp_verify_nonce( $nonce, 'ashbsb_box_' . $order_id ) ) {
			return;
		}
		$sub = Subscription::get( $order_id );
		if ( null === $sub ) {
			return;
		}
		$action = isset( $_POST['ashbsb_action'] ) && is_string( $_POST['ashbsb_action'] ) ? sanitize_key( wp_unslash( $_POST['ashbsb_action'] ) ) : '';
		$date   = isset( $_POST['ashbsb_next_date'] ) && is_string( $_POST['ashbsb_next_date'] ) ? sanitize_text_field( wp_unslash( $_POST['ashbsb_next_date'] ) ) : '';

		// Only apply the date when it was edited in the box. Comparing with what the box showed (not with what is
		// saved now) keeps a stale box from moving back a date that changed after the page was opened.
		$shown = isset( $_POST['ashbsb_next_date_shown'] ) && is_string( $_POST['ashbsb_next_date_shown'] ) ? sanitize_text_field( wp_unslash( $_POST['ashbsb_next_date_shown'] ) ) : '';
		if ( $shown === $date ) {
			$date = '';
		}
		foreach ( self::apply( $sub, $action, $date ) as $message ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( $message );
			}
		}
	}

	/**
	 * Apply an admin action and/or a new next payment date.
	 *
	 * @param Subscription $sub       Subscription.
	 * @param string       $action    One of the ACTIONS keys, or '' for none.
	 * @param string       $next_date New next payment date as Y-m-d in the store's time zone, or ''.
	 * @return string[] Problems to show the user (empty when everything applied).
	 */
	public static function apply( Subscription $sub, string $action, string $next_date ): array {
		$problems = array();
		$user     = wp_get_current_user();
		/* translators: %s: name of the person who made the change. */
		$by = sprintf( __( 'by %s', 'ashbi-subscriptions' ), $user->exists() ? $user->display_name : __( 'the store', 'ashbi-subscriptions' ) );

		if ( isset( self::ACTIONS[ $action ] ) ) {
			$fresh = Subscription::get_fresh( $sub->id() );
			if ( 'resume' === $action && null !== $fresh && Status::can_move( $fresh->status(), Status::ACTIVE ) ) {
				// Move a past date forward before resuming, so no job is ever queued for the stale date.
				$now  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				$next = $fresh->next_payment();
				if ( null === $next || $next <= $now ) {
					$fresh->set_next_payment( $fresh->frequency()->next( $now, $fresh->anchor_day() ) );
				}
			}
			$to = self::ACTIONS[ $action ];
			if ( 'resume' === $action && null !== $fresh && Status::PENDING_CANCEL === $fresh->status() ) {
				$to = \Ashbi\Subscriptions\Account\Actions::undo_cancel_target( $fresh );
			}
			if ( null === $fresh || ! $fresh->move_to( $to, $by ) ) {
				$problems[] = __( 'That change is not possible for this subscription right now.', 'ashbi-subscriptions' );
			}
		}

		if ( '' !== $next_date ) {
			$problem = self::set_next_date( $sub, $next_date, $by );
			if ( '' !== $problem ) {
				$problems[] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Set the next payment to a store-local date, keeping the current local time of day.
	 *
	 * @param Subscription $sub  Subscription.
	 * @param string       $date Y-m-d in the store's time zone.
	 * @param string       $by   Who made the change, for the note.
	 * @return string A problem, or '' when applied.
	 */
	private static function set_next_date( Subscription $sub, string $date, string $by ): string {
		$fresh = Subscription::get_fresh( $sub->id() );
		if ( null === $fresh || Status::is_ended( $fresh->status() ) ) {
			return __( 'This subscription has ended, so its next payment date can’t be changed.', 'ashbi-subscriptions' );
		}
		$tz  = wp_timezone();
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $tz );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			return __( 'The next payment date isn’t a valid date.', 'ashbi-subscriptions' );
		}
		if ( $day < new DateTimeImmutable( 'today', $tz ) ) {
			return __( 'The next payment date can’t be in the past.', 'ashbi-subscriptions' );
		}
		$current = $fresh->next_payment();
		$time    = null !== $current ? $current->setTimezone( $tz )->format( 'H:i:s' ) : '09:00:00';
		$local   = new DateTimeImmutable( $date . ' ' . $time, $tz );
		$utc = $local->setTimezone( new DateTimeZone( 'UTC' ) );
		if ( RenewalLock::order_for( $fresh->id(), $utc ) > 0 ) {
			return __( 'A renewal order already exists for that date. Choose another date.', 'ashbi-subscriptions' );
		}
		$fresh->set_next_payment( $utc );
		if ( 'week' !== $fresh->frequency()->unit ) {
			$fresh->set_anchor_day( (int) $local->format( 'j' ) ); // Later renewals follow the new day of the month, in store time.
		}
		$fresh->order()->add_order_note(
			sprintf(
				/* translators: 1: new date, 2: who changed it. */
				__( 'Next payment date changed to %1$s %2$s.', 'ashbi-subscriptions' ),
				wp_date( (string) get_option( 'date_format' ), $local->getTimestamp() ),
				$by
			)
		);
		return '';
	}

	/**
	 * A UTC time as a store-local date, or ''.
	 *
	 * @param DateTimeImmutable|null $when Time.
	 */
	private static function local( ?DateTimeImmutable $when ): string {
		return null === $when ? '' : (string) wp_date( (string) get_option( 'date_format' ), $when->getTimestamp() );
	}
}
