#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Benchmark the api/2 rows listing on a table of 100k rows and 30 columns.

seed   creates the table and its columns through the API, then writes the rows
       straight into the database (through the API this would take hours).
run    times the cases against that table: warm, median of five rounds, in ms.

The rows are written with a database client the script starts. They bypass the search
index (#3207, out of scope here), so the table is left unindexed and a search reads the
cells, as it does before the index is built. For example:

    python3 tests/benchmark/rows-api.py seed --base http://127.0.0.1:8080 \
        --user admin --password-file app-password.txt \
        --sql-command "psql -q -h 127.0.0.1 -U nextcloud nextcloud"
    python3 tests/benchmark/rows-api.py run --base http://127.0.0.1:8080 \
        --user admin --password-file app-password.txt --table <id>

For MariaDB pass --dialect mysql and a command such as "mysql nextcloud".
Sign in with an app password: a login password adds the hash check to every request.
"""

import argparse
import base64
import json
import statistics
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

ROUNDS = 5
WARMUP = 2
TEXT_COLUMNS = 12
NUMBER_COLUMNS = 10
SELECTION_COLUMNS = 4
DATETIME_COLUMNS = 4
SELECTION_OPTIONS = ["red", "orange", "yellow", "green", "blue", "indigo", "violet", "grey"]
WORDS = ["alpha", "bravo", "charlie", "delta", "echo", "foxtrot", "golf", "hotel", "india", "juliet"]
TARGETS_MS = {"page": 500, "count": 300, "grouped-count": 1000, "open-application": 1000, "create": None, "update": None}


class Client:
	def __init__(self, base, user, password):
		self.root = base.rstrip("/")
		self.user = user
		self.base = self.root + "/ocs/v2.php/apps/tables"
		token = base64.b64encode(f"{user}:{password}".encode()).decode()
		self.headers = {
			"Authorization": f"Basic {token}",
			"OCS-APIRequest": "true",
			"Accept": "application/json",
			"Content-Type": "application/json",
		}

	def call(self, method, path, body=None, query=None, timeout=120):
		url = (self.root + "/index.php/apps/tables" if path.startswith("/api/1/") else self.base) + path
		if query:
			url += "?" + urllib.parse.urlencode(query)
		data = json.dumps(body).encode() if body is not None else None
		request = urllib.request.Request(url, data=data, method=method, headers=self.headers)
		started = time.perf_counter()
		try:
			with urllib.request.urlopen(request, timeout=timeout) as response:
				payload = json.loads(response.read() or b"null")
				if path.startswith("/api/1/"):
					payload = {"ocs": {"data": payload}}
				status = response.status
		except urllib.error.HTTPError as error:
			payload = error.read().decode(errors="replace")[:300]
			status = error.code
		return status, (time.perf_counter() - started) * 1000, payload


	def upload(self, name, content):
		"""Puts a file in the user's Files, where the import reads it."""
		url = f"{self.root}/remote.php/dav/files/{urllib.parse.quote(self.user)}/{urllib.parse.quote(name)}"
		headers = {"Authorization": self.headers["Authorization"], "Content-Type": "text/csv"}
		request = urllib.request.Request(url, data=content.encode(), method="PUT", headers=headers)
		with urllib.request.urlopen(request, timeout=120) as response:
			return response.status


def import_csv(client, table, columns, rows):
	"""A CSV of rows rows with the titles of the given columns, imported into the table; ms and status."""
	header = ",".join(column["title"] for column in columns)
	lines = [header]
	for n in range(rows):
		values = []
		for column in columns:
			if column["type"] == "number":
				values.append(f"{(n * 7) % 1000}.5")
			elif column["type"] == "datetime":
				values.append(f"2025-{1 + n % 12:02d}-{1 + n % 28:02d}")
			elif column["type"] == "selection":
				values.append("green")
			else:
				values.append(f"imported {WORDS[n % len(WORDS)]} {n}")
		lines.append(",".join(values))
	client.upload("tables-benchmark-import.csv", "\n".join(lines) + "\n")
	status, elapsed, payload = client.call(
		"POST", f"/api/1/import/table/{table}", {"path": "/tables-benchmark-import.csv", "createMissingColumns": False}, timeout=1800,
	)
	return round(elapsed, 1), status, payload


def data_of(status, payload, what):
	if status >= 400:
		sys.exit(f"{what} answered {status}: {payload}")
	return payload["ocs"]["data"]


def seed(client, args):
	table = data_of(*client.call("POST", "/api/2/tables", {"title": "Benchmark 100k", "template": "custom"})[::2], "create table")
	table_id = table["id"]
	columns = {"text": [], "number": [], "selection": [], "datetime": []}

	def column(kind, title, extra):
		body = {"baseNodeId": table_id, "baseNodeType": "table", "title": title, **extra}
		status, _, payload = client.call("POST", f"/api/2/columns/{kind}", body)
		return data_of(status, payload, f"create {kind} column")

	for index in range(TEXT_COLUMNS):
		columns["text"].append(column("text", f"Text {index + 1}", {"subtype": "line"})["id"])
	for index in range(NUMBER_COLUMNS):
		columns["number"].append(column("number", f"Number {index + 1}", {"numberDecimals": 2})["id"])
	options = json.dumps([{"id": i + 1, "label": label} for i, label in enumerate(SELECTION_OPTIONS)])
	for index in range(SELECTION_COLUMNS):
		columns["selection"].append(column("selection", f"Selection {index + 1}", {"selectionOptions": options})["id"])
	for index in range(DATETIME_COLUMNS):
		columns["datetime"].append(column("datetime", f"Date {index + 1}", {"subtype": "date"})["id"])

	sql = (pg_seed_sql if args.dialect == "pgsql" else mysql_seed_sql)(args.prefix, table_id, columns, args.rows, args.user)
	sql += unindexed_sql(args.prefix, table_id)
	started = time.perf_counter()
	subprocess.run(args.sql_command, shell=True, input=sql.encode(), check=True)
	result = {"table": table_id, "rows": args.rows, "columns": columns, "seedSeconds": round(time.perf_counter() - started, 1)}
	print(json.dumps(result))


def unindexed_sql(prefix, table_id):
	"""A new table is marked indexed while it is empty; unmarked, a search reads the cells."""
	return f"DELETE FROM {prefix}tables_search_indexed WHERE table_id = {table_id};\n"


def cell_sql(prefix, kind, column_id, value_sql, series, user):
	return (
		f"INSERT INTO {prefix}tables_row_cells_{kind} (column_id, row_id, value, last_edit_at, last_edit_by) "
		f"SELECT {column_id}, r.id, {value_sql}, r.created_at, '{user}' FROM {series};\n"
	)


def cell_values(prefix, columns, series, user, word, number, option, date):
	parts = []
	for index, column_id in enumerate(columns["text"]):
		parts.append(cell_sql(prefix, "text", column_id, word(index), series, user))
	for index, column_id in enumerate(columns["number"]):
		parts.append(cell_sql(prefix, "number", column_id, number(index), series, user))
	for index, column_id in enumerate(columns["selection"]):
		parts.append(cell_sql(prefix, "selection", column_id, option(index), series, user))
	for index, column_id in enumerate(columns["datetime"]):
		parts.append(cell_sql(prefix, "datetime", column_id, date(index), series, user))
	return "".join(parts)


def pg_seed_sql(prefix, table_id, columns, rows, user):
	words = "ARRAY[" + ",".join(f"'{w}'" for w in WORDS) + "]"
	series = f"(SELECT id, created_at, row_number() OVER (ORDER BY id) AS n FROM {prefix}tables_row_sleeves WHERE table_id = {table_id}) r"
	return (
		"BEGIN;\n"
		f"INSERT INTO {prefix}tables_row_sleeves (table_id, created_by, created_at, last_edit_by, last_edit_at, uuid) "
		f"SELECT {table_id}, '{user}', now() - (g || ' minutes')::interval, '{user}', now(), gen_random_uuid()::text "
		f"FROM generate_series(1, {rows}) g;\n"
		+ cell_values(
			prefix, columns, series, user,
			lambda i: f"({words})[1 + ((r.n * {i + 7}) % {len(WORDS)})] || ' ' || ({words})[1 + ((r.n / {i + 3}) % {len(WORDS)})] || ' ' || r.n",
			lambda i: f"((r.n * {i + 13}) % 100000) / 100.0",
			lambda i: f"(1 + ((r.n * {i + 5}) % {len(SELECTION_OPTIONS)}))::text",
			lambda i: f"to_char(date '2020-01-01' + ((r.n * {i + 11}) % 3650)::int, 'YYYY-MM-DD')",
		)
		+ "COMMIT;\nANALYZE;\n"
	)


def mysql_seed_sql(prefix, table_id, columns, rows, user):
	words = "ELT({}, " + ",".join(f"'{w}'" for w in WORDS) + ")"
	series = f"(SELECT id, created_at, ROW_NUMBER() OVER (ORDER BY id) AS n FROM {prefix}tables_row_sleeves WHERE table_id = {table_id}) r"
	return (
		"SET SESSION max_recursive_iterations = 10000000;\nSTART TRANSACTION;\n"
		f"INSERT INTO {prefix}tables_row_sleeves (table_id, created_by, created_at, last_edit_by, last_edit_at, uuid) "
		f"WITH RECURSIVE g(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM g WHERE n < {rows}) "
		f"SELECT {table_id}, '{user}', NOW() - INTERVAL n MINUTE, '{user}', NOW(), UUID() FROM g;\n"
		+ cell_values(
			prefix, columns, series, user,
			lambda i: f"CONCAT({words.format(f'1 + ((r.n * {i + 7}) % {len(WORDS)})')}, ' ', {words.format(f'1 + (FLOOR(r.n / {i + 3}) % {len(WORDS)})')}, ' ', r.n)",
			lambda i: f"((r.n * {i + 13}) % 100000) / 100.0",
			lambda i: f"CAST(1 + ((r.n * {i + 5}) % {len(SELECTION_OPTIONS)}) AS CHAR)",
			lambda i: f"DATE_FORMAT(DATE_ADD('2020-01-01', INTERVAL ((r.n * {i + 11}) % 3650) DAY), '%Y-%m-%d')",
		)
		+ "COMMIT;\n"
	)


def timed(operation):
	for _ in range(WARMUP):
		operation()
	medians, statuses = [], set()
	for _ in range(ROUNDS):
		status, elapsed, _ = operation()
		statuses.add(status)
		medians.append(elapsed)
	return round(statistics.median(medians), 1), sorted(statuses)


def has_menu(client):
	"""True when the branch serves the application menu routes: an unknown OCS route answers 998 "Invalid query"."""
	_, _, payload = client.call("GET", "/api/2/contexts/0/menu")
	return "Invalid query" not in str(payload)


def seed_application(client, table, menu_items=10):
	"""An application over the table with as many grid pages as menu items, each item opening one page."""
	created = data_of(*client.call("POST", "/api/2/contexts", {"name": "Benchmark application", "iconName": "equalizer", "nodes": [{"id": table, "type": 0, "permissions": 1}]})[::2], "create application")
	context = created["id"]
	pages = []
	for i in range(1, menu_items + 1):
		page = data_of(*client.call("POST", f"/api/2/contexts/{context}/pages", {"title": f"Page {i}"})[::2], "create page")
		pages.append(page["id"])
		data_of(*client.call("POST", f"/api/2/contexts/{context}/menu", {"title": f"Page {i}", "target": {"pageId": page["id"]}})[::2], "create menu item")
	return context, pages


def run(client, args):
	table = args.table
	columns = data_of(*client.call("GET", f"/api/2/columns/table/{table}")[::2], "list columns")
	by_title = {c["title"]: c["id"] for c in columns}
	text, number, selection = by_title["Text 1"], by_title["Number 1"], by_title["Selection 1"]
	listing = f"/api/2/tables/{table}/rows"
	page_filter = {f"filter[{text}][contains]": "bravo", "sort": f"-{number}", "limit": "50"}
	cases = {
		"page": lambda: client.call("GET", listing, query=page_filter),
		"count": lambda: client.call("GET", listing, query={f"filter[{text}][contains]": "bravo", "limit": "1"}),
		"page-unfiltered": lambda: client.call("GET", listing, query={"limit": "50", "page": "1000"}),
		"filter-selection": lambda: client.call("GET", listing, query={f"filter[{selection}]": "3", "limit": "50"}),
		"search": lambda: client.call("GET", listing, query={"search": "charlie", "limit": "50"}),
	}
	aggregate = f"/api/2/tables/{table}/aggregate"
	if client.call("GET", aggregate)[0] == 200:
		# One count per option is what a grouped count costs over this endpoint: it has no group-by.
		def grouped_count():
			calls = [client.call("GET", aggregate, query={f"filter[{selection}]": str(option)}) for option in range(1, len(SELECTION_OPTIONS) + 1)]
			return max(c[0] for c in calls), sum(c[1] for c in calls), [c[2] for c in calls]
		cases["grouped-count"] = grouped_count
		sum_filter = {"aggregate": "sum", "field": str(number), f"filter[{selection}]": "3", f"filter[{text}][contains]": "bravo"}
		cases["sum"] = lambda: client.call("GET", aggregate, query=sum_filter)
	else:
		print(f"{'grouped-count':17} skipped: no aggregate endpoint on this branch", flush=True)
	if has_menu(client):
		context, pages = seed_application(client, table)
		# What the application route needs before its first page can draw: the application, its menu, the page, and a page of rows.
		def open_application():
			calls = [
				client.call("GET", f"/api/2/contexts/{context}"),
				client.call("GET", f"/api/2/contexts/{context}/menu"),
				client.call("GET", f"/api/2/contexts/{context}/pages/{pages[0]}"),
				client.call("GET", listing, query={"limit": "50"}),
			]
			return max(c[0] for c in calls), sum(c[1] for c in calls), [c[2] for c in calls]
		cases["open-application"] = open_application
	else:
		print(f"{'open-application':17} skipped: no application menu on this branch", flush=True)
	results = {}
	status, _, payload = cases["count"]()
	print(f"{'filter matches':17} {data_of(status, payload, 'count')['total']} of {data_of(*client.call('GET', listing, query={'limit': '1'})[::2], 'total')['total']} rows", flush=True)
	for name, operation in cases.items():
		median, statuses = timed(operation)
		target = TARGETS_MS.get(name)
		results[name] = {"medianMs": median, "statuses": statuses, "targetMs": target}
		verdict = "" if target is None else ("within target" if median <= target and statuses == [200] else "OVER")
		print(f"{name:17} {median:9.1f} ms  status {statuses}  {verdict}", flush=True)

	status, _, payload = client.call("GET", listing, query={"limit": "1"})
	row_id = data_of(status, payload, "first row")["results"][0]["id"]
	create_body = {"data": {str(text): "benchmark row", str(number): 1}}
	median, statuses = timed(lambda: client.call("POST", listing, create_body))
	results["create"] = {"medianMs": median, "statuses": statuses}
	print(f"{'create':17} {median:9.1f} ms  status {statuses}", flush=True)
	update_body = {"data": [{"columnId": number, "value": 2}]}
	median, statuses = timed(lambda: client.call("PUT", f"{listing}/{row_id}", update_body))
	results["update"] = {"medianMs": median, "statuses": statuses}
	print(f"{'update':17} {median:9.1f} ms  status {statuses}", flush=True)
	if args.import_rows:
		elapsed, status, payload = import_csv(client, table, columns, args.import_rows)
		results["import"] = {"ms": elapsed, "status": status, "rows": args.import_rows}
		detail = payload["ocs"]["data"] if status == 200 else payload
		print(f"{'import':17} {elapsed:9.1f} ms  status [{status}]  {args.import_rows} rows, once  {json.dumps(detail)[:200]}", flush=True)
	if args.json:
		with open(args.json, "w", encoding="utf-8") as handle:
			json.dump(results, handle, indent=2)


def main():
	parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
	parser.add_argument("action", choices=["seed", "run"])
	parser.add_argument("--base", default="http://127.0.0.1:8080")
	parser.add_argument("--user", default="admin")
	parser.add_argument("--password-file", required=True)
	parser.add_argument("--rows", type=int, default=100000)
	parser.add_argument("--dialect", choices=["pgsql", "mysql"], default="pgsql")
	parser.add_argument("--prefix", default="oc_")
	parser.add_argument("--sql-command", help="database client that reads SQL on stdin (seed)")
	parser.add_argument("--table", type=int, help="table id that seed printed (run)")
	parser.add_argument("--import-rows", type=int, default=0, help="also import a CSV of this many rows (run), 10000 in the issue; adds them to the table")
	parser.add_argument("--json", help="also write the results of run to this file")
	args = parser.parse_args()
	with open(args.password_file, encoding="utf-8") as handle:
		client = Client(args.base, args.user, handle.read().strip())
	if args.action == "seed":
		if not args.sql_command:
			parser.error("seed needs --sql-command")
		seed(client, args)
	else:
		if args.table is None:
			parser.error("run needs --table")
		run(client, args)


if __name__ == "__main__":
	main()
