#!/usr/bin/env bash
# PHPStan against the classes of FOSSBilling.
#
#   phpstan.sh DIR    DIR has a FOSSBilling checkout with its packages (composer install). The script copies the adapter into it.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
cd "${1:?folder of a FOSSBilling checkout}"
rm -rf src/library/Payment/Adapter/Turmite
cp -R "$root/Turmite" src/library/Payment/Adapter/Turmite
cp "$root/phpstan.neon" phpstan-turmite.neon
echo "<?php require __DIR__ . '/src/vendor/autoload.php';" >phpstan-turmite-bootstrap.php
src/vendor/bin/phpstan analyse --no-progress --memory-limit=2G -c phpstan-turmite.neon
