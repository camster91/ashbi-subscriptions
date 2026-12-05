<?php
/**
 * Integration (review M5): when the My Account → Subscriptions rewrite rule is missing (for example on the
 * other sites of a network-activated multisite, where the activation hook only ran on the main site), the
 * rules are refreshed once on the next page load, so the page doesn't show "not found".
 *
 * @package AshbiSubscriptions
 */

use Ashbi\Subscriptions\Account\Endpoint;

require __DIR__ . '/helpers.php';

global $wp_rewrite;
$ashbsb_old_structure = (string) get_option( 'permalink_structure' );
$ashbsb_has_rule      = static function (): bool {
	$rules = get_option( 'rewrite_rules' );
	foreach ( is_array( $rules ) ? array_keys( $rules ) : array() as $regex ) {
		if ( false !== strpos( (string) $regex, Endpoint::SLUG ) ) {
			return true;
		}
	}
	return false;
};

try {
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	WC()->query->add_endpoints(); // set_permalink_structure() clears the endpoints registered on init.
	flush_rewrite_rules( false );
	ashbsb_check( $ashbsb_has_rule(), 'setup: with pretty permalinks the rule exists after a flush' );

	// A site where the activation flag was never set and the rules were built without the endpoint.
	delete_option( Endpoint::FLUSH );
	delete_option( 'ashbsb_rules_checked' );
	$ashbsb_rules = array_filter( (array) get_option( 'rewrite_rules' ), static fn( $regex ) => false === strpos( (string) $regex, Endpoint::SLUG ), ARRAY_FILTER_USE_KEY );
	update_option( 'rewrite_rules', $ashbsb_rules );
	ashbsb_check( ! $ashbsb_has_rule(), 'setup: rule missing' );

	Endpoint::maybe_flush();
	ashbsb_check( $ashbsb_has_rule(), 'rule restored on the next load' );

	// It doesn't flush on every load once the rule is there.
	$GLOBALS['ashbsb_flushes'] = 0;
	$ashbsb_count              = static function ( $value ) {
		++$GLOBALS['ashbsb_flushes'];
		return $value;
	};
	add_filter( 'rewrite_rules_array', $ashbsb_count );
	Endpoint::maybe_flush();
	Endpoint::maybe_flush();
	remove_filter( 'rewrite_rules_array', $ashbsb_count );
	ashbsb_check( 0 === $GLOBALS['ashbsb_flushes'], 'no flush when the rule is there' );
} finally {
	$wp_rewrite->set_permalink_structure( $ashbsb_old_structure );
	WC()->query->add_endpoints();
	flush_rewrite_rules( false );
}

echo "OK review-h-rewrite\n";
