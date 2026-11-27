#!/usr/bin/env bash
# Review Focus 3: with WooCommerce off, the site still loads and admins see exactly one notice.
set -euo pipefail
run() { wp-env run cli "$@"; }
run wp plugin deactivate woocommerce
trap 'run wp plugin activate woocommerce >/dev/null' EXIT
out=$(run wp eval 'wp_set_current_user( 1 ); ob_start(); do_action( "admin_notices" ); echo ob_get_clean();')
count=$(grep -o "Ashbi Subscriptions needs WooCommerce" <<<"$out" | wc -l || true)
[ "$count" -eq 1 ] || { echo "expected one notice, got $count: $out"; exit 1; }
out=$(run wp eval 'wp_set_current_user( 0 ); ob_start(); do_action( "admin_notices" ); echo ob_get_clean();')
if grep -q "Ashbi Subscriptions" <<<"$out"; then echo "visitors must not see the notice: $out"; exit 1; fi
echo "OK no-woocommerce"
