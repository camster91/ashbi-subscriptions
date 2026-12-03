#!/usr/bin/env bash
# Build the release ZIP from the working tree, using .distignore.
# Output: dist/ashbi-subscriptions-<version>.zip, dist/SHA256SUMS, build/ashbi-subscriptions/
set -euo pipefail
cd "$(dirname "$0")/.."
SLUG=ashbi-subscriptions
VERSION=$(sed -n 's/^ \* Version: *//p' "$SLUG.php" | tr -d '[:space:]')
CONST=$(sed -n "s/^define( 'ASHBSB_VERSION', '\([^']*\)' );/\1/p" "$SLUG.php")
STABLE=$(sed -n 's/^Stable tag: *//p' readme.txt | tr -d '[:space:]')
if [ "$VERSION" != "$CONST" ] || [ "$VERSION" != "$STABLE" ]; then
  echo "Versions disagree: header=$VERSION constant=$CONST stable=$STABLE" >&2
  exit 1
fi
rm -rf build dist
mkdir -p "build/$SLUG" dist
rsync -a --exclude-from=.distignore ./ "build/$SLUG/"
( cd build && zip -qrX "../dist/$SLUG-$VERSION.zip" "$SLUG" )
( cd dist && shasum -a 256 "$SLUG-$VERSION.zip" > SHA256SUMS )
echo "dist/$SLUG-$VERSION.zip"
