<?php
/**
 * Integration: storefront look settings — cleaned values, and the buy box and account page wear them.
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Endpoint;
use Ashbi\Subscriptions\Looks;
use Ashbi\Subscriptions\Product\BuyBox;
use Ashbi\Subscriptions\Product\Plan;

require __DIR__ . '/helpers.php';

$reset = static function (): void {
	delete_option( Looks::LOOK );
	delete_option( Looks::THEME );
	delete_option( Looks::ACCENT );
	delete_option( Looks::SHADOW );
	delete_option( Looks::FONT );
};
$reset();

// Defaults.
ashbsb_check( 'minimal' === Looks::look() && 'light' === Looks::theme() && '#2457ff' === Looks::accent(), 'defaults' );

// Valid values round-trip.
update_option( Looks::LOOK, 'glass' );
update_option( Looks::THEME, 'auto' );
update_option( Looks::ACCENT, '#FF6600' );
ashbsb_check( 'glass' === Looks::look() && 'auto' === Looks::theme() && '#ff6600' === Looks::accent(), 'valid values kept (accent lower-cased)' );
ashbsb_check( ' data-ashbsb-look="glass" data-ashbsb-theme="auto"' === Looks::attributes(), 'attributes: ' . Looks::attributes() );

// Review Focus 1: bad values fall back, never printed raw.
update_option( Looks::LOOK, 'neon" onload="x' );
update_option( Looks::THEME, 'sepia' );
update_option( Looks::ACCENT, 'red;}body{display:none' );
ashbsb_check( 'minimal' === Looks::look() && 'light' === Looks::theme() && '#2457ff' === Looks::accent(), 'bad values fall back' );
ashbsb_check( '#2457ff' === Looks::clean_accent( '#zzz' ) && '#aabbcc' === Looks::clean_accent( '#abc' ), 'accent cleaning' );
ashbsb_check( 'bold' === Looks::clean_look( 'bold' ) && 'minimal' === Looks::clean_look( 'x' ), 'look cleaning' );

// Inline accent only for a non-default colour.
$reset();
ashbsb_check( '' === Looks::inline_css(), 'no inline CSS for the default accent' );
update_option( Looks::ACCENT, '#ff6600' );
ashbsb_check( 0 === strpos( Looks::inline_css(), '.ashbsb-ui{--ashbsb-accent:#ff6600' ), 'accent set on .ashbsb-ui (a :root value loses to the kit default): ' . Looks::inline_css() );

// Dark is labelled for dark-background stores (it sets light text, not a background).
$ashbsb_theme_field = current( array_filter( \Ashbi\Subscriptions\Admin\Settings::fields(), static fn( $f ) => ( $f['id'] ?? '' ) === Looks::THEME ) );
ashbsb_check( false !== stripos( $ashbsb_theme_field['options']['dark'], 'dark background' ), 'Dark option says it is for dark backgrounds' );

// Kit 1.2.0: Shadow, Font and Match my site.
update_option( Looks::SHADOW, 'hard' );
update_option( Looks::FONT, 'mono' );
ashbsb_check( false !== strpos( Looks::attributes(), ' data-ashbsb-shadow="hard" data-ashbsb-font="mono"' ), 'shadow and font print: ' . Looks::attributes() );
$reset();
if ( ! class_exists( 'WC_Admin_Settings' ) ) {
	require_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
}
if ( ! function_exists( 'woocommerce_admin_fields' ) ) {
	require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
}
ob_start();
\Ashbi\Subscriptions\Admin\Settings::output();
$settings = (string) ob_get_clean();
ashbsb_check( 1 === substr_count( $settings, 'id="ashbsb-match"' ) && false !== strpos( $settings, '<button type="button" class="button" id="ashbsb-match">' ), 'one Match my site button that does not submit' );
ashbsb_check( false !== strpos( $settings, 'id="ashbsb-match-note" role="status"' ), 'Match my site announces what it did' );
ashbsb_check( false !== strpos( $settings, 'id="ashbsb_shadow"' ) && false !== strpos( $settings, 'id="ashbsb_font"' ), 'Shadow and Font settings print' );
ashbsb_check( wp_script_is( 'ashbsb-match-site', 'enqueued' ), 'the button script loads with the tab' );

// Review Focus 2: buy box and account page carry the look.
update_option( Looks::LOOK, 'bold' );
$prod = new WC_Product_Simple();
$prod->set_name( 'Looks test' );
$prod->set_regular_price( '20' );
$prod->save();
$plan = new Plan( Plan::sanitize( array( 'enabled' => 'yes', 'frequencies' => '1_month', 'discount' => 10 ) ) );
ashbsb_check( null !== $plan, 'test product has a plan' );
ashbsb_check( false !== strpos( BuyBox::html( wc_get_product( $prod->get_id() ), $plan ), 'data-ashbsb-look="bold"' ), 'buy box wears the look' );
$user = (int) ( get_user_by( 'login', 'ashbsb_owner' ) ? get_user_by( 'login', 'ashbsb_owner' )->ID : wp_create_user( 'ashbsb_owner', wp_generate_password(), 'owner@example.com' ) );
wp_set_current_user( $user );
ob_start();
Endpoint::render( '' );
$page = (string) ob_get_clean();
ashbsb_check( false !== strpos( $page, 'class="ashbsb-ui ashbsb-account"' ) && false !== strpos( $page, 'data-ashbsb-look="bold"' ), 'account page wears the look' );

$reset();
echo "OK looks\n";
