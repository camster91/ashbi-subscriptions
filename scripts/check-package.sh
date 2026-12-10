#!/usr/bin/env bash
# Fail if the release ZIP holds anything that is not a runtime file.
set -euo pipefail
cd "$(dirname "$0")/.."
ZIP=$(ls dist/ashbi-subscriptions-*.zip 2>/dev/null | head -n1 || true)
[ -n "$ZIP" ] || { echo "No release ZIP in dist/. Run scripts/package.sh first." >&2; exit 1; }
LIST=$(unzip -Z1 "$ZIP")
BAD=$(printf '%s\n' "$LIST" | grep -E '(^|/)(tests|docs|scripts|node_modules|vendor|\.wordpress-org|\.github|\.superpowers)/|(^|/)\.[^/]+$|\.map$|composer\.(json|lock)$|phpunit\.xml|ROADMAP\.md$' || true)
if [ -n "$BAD" ]; then echo "Non-runtime files in $ZIP:"; echo "$BAD"; exit 1; fi
# UI-kit files the plugin never loads (only assets/ashbi-ui/front.css is enqueued).
UNUSED=$(printf '%s\n' "$LIST" | grep -E '/assets/ashbi-ui/(studio\.js|admin\.css|VERSION)$' || true)
if [ -n "$UNUSED" ]; then echo "Unused UI-kit files in $ZIP:"; echo "$UNUSED"; exit 1; fi
for f in ashbi-subscriptions/ashbi-subscriptions.php ashbi-subscriptions/assets/ashbi-ui/looks.php ashbi-subscriptions/assets/js/match-site.js ashbi-subscriptions/readme.txt ashbi-subscriptions/uninstall.php ashbi-subscriptions/LICENSE; do
  printf '%s\n' "$LIST" | grep -qx "$f" || { echo "Missing $f in $ZIP"; exit 1; }
done
echo "Package OK: $ZIP ($(printf '%s\n' "$LIST" | wc -l | tr -d ' ') entries)"
