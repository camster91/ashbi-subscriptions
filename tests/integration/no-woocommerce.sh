#!/usr/bin/env bash
# Review Focus 3: with WooCommerce off, the site still loads and shows one notice.
set -euo pipefail
run() { wp-env run cli "$@"; }
run wp plugin deactivate woocommerce
trap 'run wp plugin activate woocommerce >/dev/null' EXIT
out=$(run wp eval 'wp_set_current_user( 1 ); set_current_screen( "dashboard" ); ob_start(); do_action( "admin_notices" ); echo ob_get_clean();')
count=$(grep -o "Ashbi Subscriptions needs WooCommerce" <<<"$out" | wc -l)
[ "$count" -eq 1 ] || { echo "expected one notice, got $count: $out"; exit 1; }
run wp eval 'echo class_exists( "Ashbi\\Subscriptions\\Subscription", false ) ? "loaded" : "idle";' | grep -q idle
echo "OK no-woocommerce"
