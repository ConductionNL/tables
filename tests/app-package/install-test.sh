#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Generates an app from the example application, installs it and checks that its
# repair step imported the application.
# Usage: install-test.sh <server dir> <base url> <admin user> <admin password>
set -euo pipefail

SERVER=$1
BASE=$2/ocs/v2.php/apps/tables/api/2
AUTH="$3:$4"
APP_DIR=$(cd "$(dirname "$0")/../.." && pwd)
MANIFEST=$APP_DIR/tests/app-package/example-application.json
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

ocs() {
	curl -sS --fail-with-body -u "$AUTH" -H 'OCS-APIREQUEST: true' -H 'Accept: application/json' "$@"
}
table_slugs() {
	python3 -c 'import json,sys; m=json.load(sys.stdin); m=m.get("ocs",{}).get("data",m); print(" ".join(sorted(t["slug"] for t in m["tables"])))'
}

python3 -c 'import json,sys; print(json.dumps({"manifest": json.load(open(sys.argv[1]))}))' "$MANIFEST" > "$WORK/import.json"
SOURCE=$(ocs -X POST -H 'Content-Type: application/json' --data @"$WORK/import.json" "$BASE/manifest/import" \
	| python3 -c 'import json,sys; print(json.load(sys.stdin)["ocs"]["data"]["context"])')
echo "example application imported as application $SOURCE"

ocs -o "$WORK/app.zip" "$BASE/contexts/$SOURCE/app-package?version=1.0.0"
APP_ID=$(unzip -Z1 "$WORK/app.zip" | head -1 | cut -d/ -f1)
echo "generated $APP_ID"

unzip -q "$WORK/app.zip" -d "$SERVER/apps"
php "$SERVER/occ" app:enable "$APP_ID"

INSTALLED=$(php "$SERVER/occ" config:app:get "$APP_ID" context_id || true)
if [ -z "$INSTALLED" ] || [ "$INSTALLED" = "$SOURCE" ]; then
	echo "the repair step of $APP_ID imported no application" >&2
	exit 1
fi

EXPECTED=$(table_slugs < "$MANIFEST")
ACTUAL=$(ocs "$BASE/contexts/$INSTALLED/manifest" | table_slugs)
if [ "$EXPECTED" != "$ACTUAL" ]; then
	echo "application $INSTALLED has tables '$ACTUAL', expected '$EXPECTED'" >&2
	exit 1
fi
echo "$APP_ID installed as application $INSTALLED with tables: $ACTUAL"
