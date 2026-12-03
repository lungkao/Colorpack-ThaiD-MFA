#!/usr/bin/env bash
# Builds the installable Joomla package: dist/plg_multifactorauth_colorpack_thaid-<ver>.zip
# Runs the core tests first — a failing test means no package.
set -euo pipefail
cd "$(dirname "$0")"

php core/tests/run.php

VER=$(grep -oP '(?<=<version>)[^<]+' joomla/plg_multifactorauth_colorpack_thaid/colorpack_thaid.xml)
BUILD=build/plg_multifactorauth_colorpack_thaid
rm -rf build && mkdir -p "$BUILD" dist
cp -R joomla/plg_multifactorauth_colorpack_thaid/. "$BUILD/"
mkdir -p "$BUILD/lib" && cp -R core/src core/autoload.php "$BUILD/lib/"

find "$BUILD" -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
rm -f "dist/plg_multifactorauth_colorpack_thaid-$VER.zip"
(cd "$BUILD" && zip -qr "../../dist/plg_multifactorauth_colorpack_thaid-$VER.zip" .)
echo "Built dist/plg_multifactorauth_colorpack_thaid-$VER.zip"
