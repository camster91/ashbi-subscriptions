<?php
/**
 * Tiny assertion helper for wp eval-file integration scripts.
 *
 * @package AshbiSubscriptions
 */

if ( ! function_exists( 'ashbsb_check' ) ) {
	/**
	 * Throw when a check fails so wp eval-file exits non-zero.
	 *
	 * @param bool   $ok      Result.
	 * @param string $message What was checked.
	 * @throws RuntimeException When $ok is false.
	 */
	function ashbsb_check( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( 'FAILED: ' . $message );
		}
	}
}

if ( ! function_exists( 'ashbsb_other_process' ) ) {
	/**
	 * Run PHP in a separate WordPress process (a second request) and return its output.
	 * CI uses `wp eval` inside wp-env; set ASHBSB_EVAL to use another runner locally.
	 *
	 * @param string $code PHP code.
	 */
	function ashbsb_other_process( string $code ): string {
		$runner = getenv( 'ASHBSB_EVAL' );
		$cmd    = ( $runner ? $runner : 'wp eval' ) . ' ' . escapeshellarg( $code ) . ( $runner ? '' : ' --allow-root' ) . ' 2>/dev/null';
		return (string) shell_exec( $cmd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- test helper only.
	}
}

if ( ! function_exists( 'ashbsb_use_test_stripe' ) ) {
	/**
	 * Register a stand-in gateway ("stripe_ashbsbtest") with the Stripe plugin's renewal method names,
	 * so automatic renewals can be tested without network calls. Set Ashbsb_Test_Stripe_Gateway::$outcome
	 * to paid, auth, delayed or failed; every charge is recorded in ::$charged.
	 */
	function ashbsb_use_test_stripe(): void {
		if ( ! class_exists( 'Ashbsb_Test_Stripe_Gateway' ) ) {
			class Ashbsb_Test_Stripe_Gateway extends WC_Payment_Gateway { // phpcs:ignore
				public static string $outcome = 'paid';
				public static array $charged  = array();
				public static bool $saved_cards = true;
				public function is_saved_cards_enabled() {
					return self::$saved_cards;
				}
				// Like the Stripe plugin's card method: a payment method kept for later charges.
				public function is_reusable() {
					return true;
				}
				public function __construct() {
					$this->id      = 'stripe_ashbsbtest';
					$this->enabled = 'yes';
					$this->title   = 'Test card';
				}
				public function prepare_order_source( $order = null ) {
					return (object) array( 'customer' => WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( $order ) );
				}
				public function process_subscription_payment( $amount, $renewal_order, $retry = true, $previous_error = false ) {
					self::$charged[] = array( $renewal_order->get_id(), $amount, WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $renewal_order ), WC_Stripe_Order_Helper::get_instance()->get_stripe_mandate_id( $renewal_order ) );
					if ( 'throw' === self::$outcome ) {
						throw new RuntimeException( 'unexpected Stripe error' );
					}
					WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $renewal_order, 'pi_auto_' . count( self::$charged ) );
					$renewal_order->save();
					if ( 'paid' === self::$outcome ) {
						$renewal_order->payment_complete( 'ch_test' );
					} elseif ( 'auth' === self::$outcome ) {
						do_action( 'wc_gateway_stripe_process_payment_authentication_required', $renewal_order, null );
						$renewal_order->update_status( 'failed', 'awaiting authentication' );
					} elseif ( 'onhold' === self::$outcome ) {
						$renewal_order->update_status( 'on-hold', 'Stripe charge awaiting payment' );
					} elseif ( 'delayed' === self::$outcome ) {
						$renewal_order->update_status( 'pending' );
					} else {
						$renewal_order->update_status( 'failed', 'card declined' );
					}
				}
			}
		}
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $g ) {
				$g[] = 'Ashbsb_Test_Stripe_Gateway';
				return $g;
			}
		);
		WC()->payment_gateways()->init();
	}
}

if ( ! function_exists( 'ashbsb_use_test_bnpl' ) ) {
	/**
	 * Also register a one-off Stripe method ("stripe_ashbsbbnpl"), like Klarna or Afterpay: it has the renewal
	 * method names but its payment method can't be charged again later (is_reusable() is false).
	 */
	function ashbsb_use_test_bnpl(): void {
		ashbsb_use_test_stripe();
		if ( ! class_exists( 'Ashbsb_Test_Stripe_Bnpl_Gateway' ) ) {
			class Ashbsb_Test_Stripe_Bnpl_Gateway extends Ashbsb_Test_Stripe_Gateway { // phpcs:ignore
				public function __construct() {
					parent::__construct();
					$this->id    = 'stripe_ashbsbbnpl';
					$this->title = 'Test pay later';
				}
				public function is_reusable() {
					return false;
				}
			}
		}
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $g ) {
				$g[] = 'Ashbsb_Test_Stripe_Bnpl_Gateway';
				return $g;
			}
		);
		WC()->payment_gateways()->init();
	}
}
