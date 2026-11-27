<?php
/**
 * Integration: the plugin loads and declares HPOS compatibility.
 *
 * Run: wp eval-file wp-content/plugins/ashbi-subscriptions/tests/integration/boot.php
 *
 * @package AshbiSubscriptions
 */

require __DIR__ . '/helpers.php';

ashbsb_check( defined( 'ASHBSB_VERSION' ), 'plugin loaded' );
ashbsb_check( '' === \Ashbi\Subscriptions\Requirements::problem( WC_VERSION ), 'WooCommerce version accepted' );
$ashbsb_compat = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' );
ashbsb_check( in_array( 'ashbi-subscriptions/ashbi-subscriptions.php', $ashbsb_compat['compatible'], true ), 'HPOS compatibility declared' );
echo "OK boot\n";
