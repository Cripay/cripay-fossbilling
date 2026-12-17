#!/usr/bin/env bash
# Builds the FOSSBilling payment gateway zip: plugins/fossbilling/dist/cripay-fossbilling.zip. Its root holds
# manifest.json and icon.svg, as FOSSBilling's extension directory requires, and the adapter (Cripay.php, lib/), which
# FOSSBilling installs in library/Payment/Adapter/Cripay/. Copied to apps/web/public/downloads/, where cripay.app serves
# it (apps/web/lib/integrations/plugin-zip.test.ts checks that copy against the source).
#   ./plugins/fossbilling/scripts/build-zip.sh
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
php "$here/../billing-core/scripts/sync.php" --check
name="cripay-fossbilling"
out="$here/dist"
rm -rf "$out/pkg" "$out/$name.zip"
mkdir -p "$out/pkg"
cp -R "$here/Cripay/." "$out/pkg/"
find "$out/pkg" -name '.DS_Store' -delete
# Same bytes for the same files: fixed timestamps, sorted entries, no extra attributes.
find "$out/pkg" -exec touch -t 202612010000 {} +
(cd "$out/pkg" && find . -type f | sed 's|^\./||' | LC_ALL=C sort | zip -q -X -D "../$name.zip" -@)
rm -rf "$out/pkg"
web="$here/../../apps/web/public/downloads"
mkdir -p "$web"
cp "$out/$name.zip" "$web/$name.zip"
echo "$out/$name.zip ($(du -h "$out/$name.zip" | cut -f1)), copied to apps/web/public/downloads/"
