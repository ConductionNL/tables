#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Checks that an application made on a released Tables version keeps working after
# the upgrade to this checkout.
#
#   application-upgrade.sh seed     on the released version: a table, a view of it and an application with both
#   application-upgrade.sh verify   after the upgrade: the application, its slugs, its pages and its menu
#
# BASE_URL (default http://localhost:8080), TABLES_USER and TABLES_PASSWORD (default admin/admin)
# and STATE_FILE (default ./application-upgrade.state) can be set in the environment.

set -euo pipefail

BASE_URL=${BASE_URL:-http://localhost:8080}
TABLES_USER=${TABLES_USER:-admin}
TABLES_PASSWORD=${TABLES_PASSWORD:-admin}
STATE_FILE=${STATE_FILE:-./application-upgrade.state}

fail() {
	echo "FAIL: $*" >&2
	exit 1
}

api() {
	local method=$1 path=$2 body=${3:-}
	local args=(-sS -u "$TABLES_USER:$TABLES_PASSWORD" -H 'OCS-APIRequest: true' -H 'Accept: application/json' -X "$method")
	if [ -n "$body" ]; then
		args+=(-H 'Content-Type: application/json' --data "$body")
	fi
	local response
	local url="$BASE_URL/ocs/v2.php/apps/tables$path" filter='.ocs.data'
	# api/1 is an app route, not OCS
	if [[ "$path" == /api/1/* ]]; then
		url="$BASE_URL/index.php/apps/tables$path"
		filter='.'
	fi
	response=$(curl "${args[@]}" -w '\n%{http_code}' "$url")
	local status=${response##*$'\n'}
	response=${response%$'\n'*}
	case "$status" in
		2??) printf '%s' "$response" | jq -c "$filter" ;;
		*) fail "$method $path answered $status: $response" ;;
	esac
}

seed() {
	local table view context
	table=$(api POST /api/2/tables '{"title":"Upgrade check","emoji":"📋","template":"custom"}' | jq -r '.id')
	[ -n "$table" ] && [ "$table" != null ] || fail 'no table id'
	view=$(api POST "/api/1/tables/$table/views" '{"title":"Upgrade check view"}' | jq -r '.id')
	[ -n "$view" ] && [ "$view" != null ] || fail 'no view id'
	context=$(api POST /api/2/contexts "$(jq -nc --argjson table "$table" --argjson view "$view" \
		'{name:"Upgrade check application",iconName:"star",description:"",nodes:[{id:$table,type:0,permissions:1},{id:$view,type:1,permissions:1}]}')" \
		| jq -r '.id')
	[ -n "$context" ] && [ "$context" != null ] || fail 'no application id'
	printf 'TABLE_ID=%s\nVIEW_ID=%s\nCONTEXT_ID=%s\n' "$table" "$view" "$context" > "$STATE_FILE"
	echo "seeded table $table, view $view, application $context"
}

verify() {
	[ -f "$STATE_FILE" ] || fail "no $STATE_FILE: run seed on the released version first"
	# shellcheck source=/dev/null
	. "$STATE_FILE"

	local context menu
	context=$(api GET "/api/2/contexts/$CONTEXT_ID")
	[ "$(printf '%s' "$context" | jq -r '.name')" = 'Upgrade check application' ] || fail 'the application lost its name'

	local table_rel view_rel
	table_rel=$(printf '%s' "$context" | jq -r --argjson id "$TABLE_ID" '[.nodes[] | select(.node_type == 0 and .node_id == $id) | .id][0] // empty')
	view_rel=$(printf '%s' "$context" | jq -r --argjson id "$VIEW_ID" '[.nodes[] | select(.node_type == 1 and .node_id == $id) | .id][0] // empty')
	[ -n "$table_rel" ] || fail 'the application lost its table'
	[ -n "$view_rel" ] || fail 'the application lost its view'

	# applications and nodes made before slugs existed get the automatic slugs
	[ "$(printf '%s' "$context" | jq -r '.slug // empty')" = "application_$CONTEXT_ID" ] || fail "the application should have the slug application_$CONTEXT_ID"
	local node_slugs
	node_slugs=$(printf '%s' "$context" | jq -c --argjson table "$table_rel" --argjson view "$view_rel" \
		'[(.nodes[] | select(.id == $table) | .slug), (.nodes[] | select(.id == $view) | .slug)]')
	[ "$node_slugs" = "[\"table_$TABLE_ID\",\"view_$VIEW_ID\"]" ] || fail "the nodes should have the slugs table_$TABLE_ID and view_$VIEW_ID, they have $node_slugs"

	printf '%s' "$context" | jq -e '[.pages[]] | length > 0' > /dev/null || fail 'the application has no pages'
	printf '%s' "$context" | jq -e '[.pages[] | .slug // "" | select(. == "")] | length == 0' > /dev/null || fail 'a page has no slug'
	printf '%s' "$context" | jq -e '[.pages[] | select(.page_type == "startpage")] | length == 1' > /dev/null || fail 'the application has no single start page'

	menu=$(api GET "/api/2/contexts/$CONTEXT_ID/menu" | jq -c 'if type == "array" then . else .menu end')
	local node_targets
	node_targets=$(printf '%s' "$menu" | jq -c '[.[] | .target.nodeRelId // empty]')
	[ "$node_targets" = "[$table_rel,$view_rel]" ] || fail "the menu should list the table and then the view (node relations [$table_rel,$view_rel]), it lists $node_targets"
	printf '%s' "$menu" | jq -e '[.[] | select(.target.pageId != null)] | length == 1' > /dev/null || fail 'the menu should open the start page once'

	api GET "/api/2/tables/$TABLE_ID" > /dev/null
	api GET "/api/1/views/$VIEW_ID" > /dev/null
	echo "application $CONTEXT_ID kept its table, view, pages and menu, and has its slugs"
}

case "${1:-}" in
	seed) seed ;;
	verify) verify ;;
	*) echo "usage: $0 seed|verify" >&2; exit 2 ;;
esac
