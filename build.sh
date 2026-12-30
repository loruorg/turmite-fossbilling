#!/usr/bin/env bash
# Builds dist/turmite.zip, the package for the extension directory of FOSSBilling. The files are at the root of the zip.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p dist
rm -f dist/turmite.zip
cp LICENSE Turmite/LICENSE
trap 'rm -f Turmite/LICENSE' EXIT
(cd Turmite && find . -type f ! -name .DS_Store | sed 's#^\./##' | LC_ALL=C sort | zip -qX ../dist/turmite.zip -@)
echo dist/turmite.zip
