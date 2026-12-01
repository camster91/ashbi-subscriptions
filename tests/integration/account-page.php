<?php
/**
 * Integration: the Subscriptions page under My Account and its form handler.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Endpoint;
use Ashbi\Subscriptions\Account\Handler;
use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Subscription;

require __DIR__ . '/helpers.php';

add_filter( 'pre_wp_mail', '__return_true' );
$utc   = new DateTimeZone( 'UTC' );
$owner = (int) ( get_user_by( 'login', 'ashbsb_owner' ) ? get_user_by( 'login', 'ashbsb_owner' )->ID : wp_create_user( 'ashbsb_owner', wp_generate_password(), 'owner@example.com' ) );
$other = (int) ( get_user_by( 'login', 'ashbsb_other' ) ? get_user_by( 'login', 'ashbsb_other' )->ID : wp_create_user( 'ashbsb_other', wp_generate_password(), 'other@example.com' ) );
$prod  = new WC_Product_Simple();
$prod->set_name( 'Page test beans' );
$prod->set_regular_price( '15' );
$prod->set_virtual( true );
$prod->save();
$o = wc_create_order( array( 'customer_id' => $owner ) );
$o->set_billing_email( 'owner@example.com' );
$o->set_payment_method( 'cod' );
$o->set_payment_method_title( 'Cash on delivery' );
$o->get_item( $o->add_product( $prod, 1 ) )->save();
$o->calculate_totals();
$o->save();
$next = new DateTimeImmutable( '+12 days', $utc );
$sub  = Subscription::start( $o, Frequency::from( 'month', 1 ), (int) $next->format( 'j' ), 'active', $next, 'Then $15 every month.' );
$out  = static function ( string $value ): string {
	ob_start();
	Endpoint::render( $value );
	return (string) ob_get_clean();
};

// Endpoint wiring.
ashbsb_check( isset( WC()->query->get_query_vars()[ Endpoint::SLUG ] ), 'query var registered' );
$menu = apply_filters( 'woocommerce_account_menu_items', array( 'dashboard' => 'Dashboard', 'orders' => 'Orders', 'customer-logout' => 'Log out' ), array() );
ashbsb_check( array( 'dashboard', 'orders', Endpoint::SLUG, 'customer-logout' ) === array_keys( $menu ), 'menu item after Orders: ' . implode( ',', array_keys( $menu ) ) );
ashbsb_check( 'Subscriptions' === apply_filters( 'woocommerce_endpoint_' . Endpoint::SLUG . '_title', '', Endpoint::SLUG ), 'page title' );

// List: own only.
wp_set_current_user( $owner );
$list = $out( '' );
ashbsb_check( false !== strpos( $list, '#' . $o->get_order_number() ) && false !== strpos( $list, 'Active' ), 'own subscription listed' );
wp_set_current_user( $other );
ashbsb_check( false === strpos( $out( '' ), '#' . $o->get_order_number() ), 'not in another customer\'s list' );

// Review Focus 1: someone else's ID shows nothing of it.
$theirs = $out( (string) $sub->id() );
ashbsb_check( false === strpos( $theirs, 'Page test beans' ) && false === strpos( $theirs, 'ashbsb_nonce' ), 'other customer sees nothing' );

// Detail: next date, plan, payment method, allowed actions only.
wp_set_current_user( $owner );
$detail = $out( (string) $sub->id() );
ashbsb_check( false !== strpos( $detail, (string) wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() ) ), 'next date shown' );
ashbsb_check( false !== strpos( $detail, 'Page test beans' ) && false !== strpos( $detail, 'Cash on delivery' ) && false !== strpos( $detail, 'Then $15 every month.' ), 'items, payment method and plan shown' );
ashbsb_check( false !== strpos( $detail, 'value="skip"' ) && false !== strpos( $detail, 'value="pause"' ) && false === strpos( $detail, 'value="resume"' ), 'active: skip and pause, no resume' );
ashbsb_check( 2 <= substr_count( $detail, 'ashbsb-button' ) && false !== strpos( $detail, 'ashbsb-button is-quiet' ), 'actions use the kit buttons (cancel is the quiet one)' );
ashbsb_check( false === strpos( $detail, 'value="cancel"' ) && false !== strpos( $detail, 'ashbsb_confirm=cancel' ), 'cancel is a first click, not a form' );
$_GET['ashbsb_confirm'] = 'cancel';
$confirm = $out( (string) $sub->id() );
unset( $_GET['ashbsb_confirm'] );
ashbsb_check( false !== strpos( $confirm, 'value="cancel"' ) && false !== strpos( $confirm, 'name="ashbsb_reason"' ) && false !== strpos( $confirm, 'value="final"' ), 'second click: confirm form with reason' );

// Handler: Review Focus 2 (nonce) and the two-click cancel.
$nonce = wp_create_nonce( 'ashbsb_account_' . $sub->id() );
$post  = array( 'ashbsb_sub' => (string) $sub->id(), 'ashbsb_action' => 'skip', 'ashbsb_nonce' => 'bad' );
ashbsb_check( ! Handler::handle( $post, $owner )['ok'], 'bad nonce refused' );
ashbsb_check( $next->getTimestamp() === Subscription::get_fresh( $sub->id() )->next_payment()->getTimestamp(), 'bad nonce changed nothing' );
wp_set_current_user( $other );
$post['ashbsb_nonce'] = wp_create_nonce( 'ashbsb_account_' . $sub->id() );
ashbsb_check( ! Handler::handle( $post, $other )['ok'], 'another customer refused even with their own nonce' );
wp_set_current_user( $owner );
ashbsb_check( ! Handler::handle( array( 'ashbsb_sub' => (string) $sub->id(), 'ashbsb_action' => 'cancel', 'ashbsb_nonce' => $nonce ), $owner )['ok'], 'cancel without the final step refused' );
ashbsb_check( 'active' === Subscription::get_fresh( $sub->id() )->status(), 'still active after one click' );
$res = Handler::handle( array( 'ashbsb_sub' => (string) $sub->id(), 'ashbsb_action' => 'cancel', 'ashbsb_step' => 'final', 'ashbsb_reason' => 'Moving', 'ashbsb_nonce' => $nonce ), $owner );
ashbsb_check( $res['ok'] && '' !== $res['message'] && 'pending_cancel' === Subscription::get_fresh( $sub->id() )->status(), 'two clicks cancel' );
$after = $out( (string) $sub->id() );
ashbsb_check( false !== strpos( $after, 'value="keep"' ) && false === strpos( $after, 'value="skip"' ), 'pending cancel: only keep' );
$res = Handler::handle( array( 'ashbsb_sub' => (string) $sub->id(), 'ashbsb_action' => 'pause', 'ashbsb_periods' => '2', 'ashbsb_nonce' => $nonce ), $owner );
ashbsb_check( ! $res['ok'], 'pause not allowed while pending cancel' );

echo "OK account-page\n";
