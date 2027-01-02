#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Prints the environment for `npm run test:newman`: one app password per role,
# made with occ in the given Nextcloud container. Keep the output out of git.
#
#   tests/postman/app-passwords.sh <container> [builder user reader outsider]
#   eval "$(tests/postman/app-passwords.sh my-nextcloud)"
set -euo pipefail
container=${1:?name of the Nextcloud container}
users=("${2:-builder}" "${3:-casework-user}" "${4:-reader}" "${5:-outsider}")
roles=(BUILDER USER READER OUTSIDER)
for i in 0 1 2 3; do
	token=$(docker exec -u www-data "$container" php occ user:auth-tokens:add --name=tables-journeys "${users[$i]}" </dev/null 2>/dev/null | tail -n 1)
	echo "export TABLES_${roles[$i]}_USER=${users[$i]}"
	echo "export TABLES_${roles[$i]}_TOKEN=${token}"
done
