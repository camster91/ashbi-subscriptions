<?php
/**
 * Integration: pre-release naming — prefixed email template files and a prefixed My Account endpoint
 * (so the page doesn't clash with other subscription plugins' "subscriptions" endpoint).
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Endpoint;
use Ashbi\Subscriptions\Emails\EmailBase;

require __DIR__ . '/helpers.php';

// Email templates: every file is prefixed, and every email points at an existing prefixed file.
$ashbsb_found = 0;
foreach ( WC()->mailer()->get_emails() as $ashbsb_email ) {
	if ( ! $ashbsb_email instanceof EmailBase ) {
		continue;
	}
	++$ashbsb_found;
	foreach ( array( $ashbsb_email->template_html, $ashbsb_email->template_plain ) as $ashbsb_tpl ) {
		ashbsb_check( 1 === preg_match( '#^emails/(plain/)?ashbsb-[a-z-]+\.php$#', (string) $ashbsb_tpl ), $ashbsb_email->id . ' template is prefixed: ' . $ashbsb_tpl );
		ashbsb_check( is_readable( ASHBSB_DIR . 'templates/' . $ashbsb_tpl ), $ashbsb_email->id . ' template exists: ' . $ashbsb_tpl );
	}
}
ashbsb_check( 5 === $ashbsb_found, 'five subscription emails, found ' . $ashbsb_found );
foreach ( array_merge( glob( ASHBSB_DIR . 'templates/emails/*.php' ), glob( ASHBSB_DIR . 'templates/emails/plain/*.php' ) ) as $ashbsb_file ) {
	ashbsb_check( 0 === strpos( basename( $ashbsb_file ), 'ashbsb-' ), 'email template file is prefixed: ' . $ashbsb_file );
}

// My Account endpoint: prefixed slug and URL, menu label still "Subscriptions".
ashbsb_check( 'ashbsb-subscriptions' === Endpoint::SLUG, 'endpoint slug is prefixed, got ' . Endpoint::SLUG );
ashbsb_check( isset( WC()->query->get_query_vars()['ashbsb-subscriptions'] ) && ! isset( WC()->query->get_query_vars()['subscriptions'] ), 'only the prefixed query var is registered' );
ashbsb_check( false !== strpos( Endpoint::url( 42 ), 'ashbsb-subscriptions' ), 'page URL uses the prefixed slug: ' . Endpoint::url( 42 ) );
$ashbsb_menu = apply_filters( 'woocommerce_account_menu_items', array( 'dashboard' => 'Dashboard', 'orders' => 'Orders' ), array() );
ashbsb_check( 'Subscriptions' === ( $ashbsb_menu['ashbsb-subscriptions'] ?? '' ), 'menu label is still "Subscriptions"' );

echo "OK prerelease\n";
