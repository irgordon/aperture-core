#!/usr/bin/env bash
# Builds build/aperture.zip from plugin/ only. Identical input gives an identical file.
set -euo pipefail
cd "$(dirname "$0")/.."
export TZ=UTC LC_ALL=C
epoch="${SOURCE_DATE_EPOCH:-315532800}"
rm -rf build
mkdir -p build/aperture
cp -R plugin/. build/aperture/
cp LICENSE build/aperture/
find build/aperture -name '.*' -delete
find build/aperture -type d -exec chmod 755 {} +
find build/aperture -type f -exec chmod 644 {} +
timestamp=$(php -r 'echo gmdate("YmdHi.s", (int) $argv[1]);' "$epoch")
find build/aperture -exec touch -t "$timestamp" {} +
cd build
find aperture -type f | sort | zip -X -q aperture.zip -@
php -r 'echo hash_file("sha256", "aperture.zip"), "  aperture.zip", PHP_EOL;' > aperture.zip.sha256
