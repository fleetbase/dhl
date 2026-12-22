#!/bin/bash
# Runs this extension's tests against Fleetbase's carrier framework (core-api) as Pallet uses it: a copy of Pallet's server with its vendor folder
# (Laravel, Testbench, Pest, core-api, fleetops), this extension beside it, on SQLite. Nothing is installed, no
# network is used (every carrier call is faked), and the dev database is not touched.
#
#   server/tests/lab.sh                  all tests of this extension
#   server/tests/lab.sh --filter=webhook
#
# LAB is the lab's folder (default: fleetbase-carrier-lab in the temp folder); VENDOR a folder with Pallet's installed dev dependencies to clone when the lab is new
# (make one with `composer install` in a copy of packages/pallet).
set -e
HERE="$(cd "$(dirname "$0")/../.." && pwd)"
NAME="$(basename "$HERE")"
P="$(dirname "$HERE")"
LAB="${LAB:-${TMPDIR:-/tmp}/fleetbase-carrier-lab}"
VENDOR="${VENDOR:-}"
if [ ! -d "$LAB/server_vendor" ]; then
    [ -n "$VENDOR" ] && [ -d "$VENDOR/server_vendor" ] || { echo "The lab at $LAB is new: set VENDOR to a copy of packages/pallet after composer install (it has server_vendor/)."; exit 1; }
    mkdir -p "$LAB"; cp -Rc "$VENDOR/server_vendor" "$LAB/server_vendor"; cp "$VENDOR/composer.json" "$VENDOR/composer.lock" "$VENDOR/phpunit.xml.dist" "$LAB/"; ln -sfn server_vendor "$LAB/vendor"
fi
# one run at a time in this lab
L="$LAB/pest.lock"; while ! mkdir "$L" 2>/dev/null; do sleep 3; done; trap 'rmdir "$L"' EXIT
cd "$LAB"
rsync -a --delete "$P/pallet/server/" server/
# the carrier framework is core-api's: lay the checkout's copy over the lab's installed core
C=server_vendor/fleetbase/core-api
rsync -a --delete "$P/core-api/src/Carriers/" $C/src/Carriers/
cp "$P/core-api/src/Models/CarrierAccount.php" $C/src/Models/
cp "$P/core-api/src/Http/Controllers/CarrierWebhookController.php" $C/src/Http/Controllers/
cp "$P"/core-api/migrations/*_create_carrier_accounts_table.php $C/migrations/
mkdir -p "ext/$NAME"
rsync -a --delete "$HERE/server/" "ext/$NAME/server/"
python3 - "$NAME" <<'PY'
import json, sys
name = sys.argv[1]
c = json.load(open('composer.json'))
c['autoload']['psr-4']['Fleetbase\\' + name.capitalize() + '\\'] = 'ext/' + name + '/server/src/'
json.dump(c, open('composer.json', 'w'), indent=2)
PY
composer dump-autoload -q 2>/dev/null
# the tests run from inside Pallet's test folder, where its Pest.php gives them Pallet's test case and helpers
rsync -a --delete --exclude lab.sh "$HERE/server/tests/" "server/tests/Ext-$NAME/"
php -d error_reporting="E_ALL & ~E_DEPRECATED" -d xdebug.mode=off -d memory_limit=1G server_vendor/bin/pest --colors=never --test-directory server/tests "server/tests/Ext-$NAME" "$@" 2>&1
