<?php
/**
 * Handles the forms on the Subscriptions page.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Account;

use Ashbi\Subscriptions\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the nonce, hands the change to Actions::apply(), then shows a notice and redirects back.
 */
final class Handler {

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ) );
	}

	/**
	 * Handle a posted form on the account page.
	 */
	public static function maybe_handle(): void {
		if ( ! isset( $_POST['ashbsb_action'], $_POST['ashbsb_sub'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle().
			return;
		}
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle().
		$result = self::handle( is_array( $post ) ? $post : array(), get_current_user_id() );
		wc_add_notice( $result['message'], $result['ok'] ? 'success' : 'error' );
		$id = isset( $post['ashbsb_sub'] ) && is_scalar( $post['ashbsb_sub'] ) ? absint( $post['ashbsb_sub'] ) : 0;
		wp_safe_redirect( Endpoint::url( $id ) );
		exit;
	}

	/**
	 * Check and apply one posted change.
	 *
	 * @param array<string, mixed> $post    Unslashed POST data.
	 * @param int                  $user_id Logged-in customer.
	 * @return array{ok: bool, message: string}
	 */
	public static function handle( array $post, int $user_id ): array {
		$id     = isset( $post['ashbsb_sub'] ) && is_scalar( $post['ashbsb_sub'] ) ? absint( $post['ashbsb_sub'] ) : 0;
		$action = isset( $post['ashbsb_action'] ) && is_string( $post['ashbsb_action'] ) ? sanitize_key( $post['ashbsb_action'] ) : '';
		$nonce  = isset( $post['ashbsb_nonce'] ) && is_string( $post['ashbsb_nonce'] ) ? sanitize_text_field( $post['ashbsb_nonce'] ) : '';
		$sub    = $id > 0 ? Subscription::get( $id ) : null;
		if ( null === $sub || $user_id <= 0 || ! wp_verify_nonce( $nonce, 'ashbsb_account_' . $id ) ) {
			return self::fail( __( 'That link has expired. Please try again.', 'ashbi-subscriptions' ) );
		}
		if ( 'cancel' === $action && ( $post['ashbsb_step'] ?? '' ) !== 'final' ) {
			return self::fail( __( 'Please confirm the cancellation.', 'ashbi-subscriptions' ) );
		}
		$input   = array(
			'periods' => isset( $post['ashbsb_periods'] ) && is_scalar( $post['ashbsb_periods'] ) ? (int) $post['ashbsb_periods'] : 0,
			'reason'  => isset( $post['ashbsb_reason'] ) && is_string( $post['ashbsb_reason'] ) ? $post['ashbsb_reason'] : '',
			'token'   => isset( $post['ashbsb_token'] ) && is_scalar( $post['ashbsb_token'] ) ? absint( $post['ashbsb_token'] ) : 0,
		);
		$problem = Actions::apply( $sub, $user_id, $action, $input );
		return '' === $problem ? array( 'ok' => true, 'message' => self::done( $action ) ) : self::fail( $problem );
	}

	/**
	 * A failed result.
	 *
	 * @param string $message Problem.
	 * @return array{ok: bool, message: string}
	 */
	private static function fail( string $message ): array {
		return array( 'ok' => false, 'message' => $message );
	}

	/**
	 * Success message for an action.
	 *
	 * @param string $action Action.
	 */
	private static function done( string $action ): string {
		switch ( $action ) {
			case 'skip':
				return __( 'Your next order is skipped.', 'ashbi-subscriptions' );
			case 'pause':
				return __( 'Your subscription is paused. It restarts on its own.', 'ashbi-subscriptions' );
			case 'resume':
				return __( 'Your subscription is active again.', 'ashbi-subscriptions' );
			case 'cancel':
				$emails = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();
				$sends  = isset( $emails['Ashbsb_Cancelled'] ) && $emails['Ashbsb_Cancelled']->is_enabled();
				return $sends
					? __( 'Your subscription is cancelled. We’ve emailed you a confirmation.', 'ashbi-subscriptions' )
					: __( 'Your subscription is cancelled.', 'ashbi-subscriptions' );
			case 'keep':
				return __( 'Your subscription will continue.', 'ashbi-subscriptions' );
			case 'card':
				return __( 'Your card for future orders is updated.', 'ashbi-subscriptions' );
		}
		return __( 'Updated.', 'ashbi-subscriptions' );
	}
}
