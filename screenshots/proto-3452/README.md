# Proof for #3452: rows as optional data in a manifest

This issue is API only, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3452-manifest-rows`, head ecf6beb) installed from source, on SQLite.

## Setup

- Application 1, "Project desk", owned by `admin`, with the table "Customer projects" (table 1). The table was made from the `todo` template, so it has four template rows. `admin` added two rows: "Website relaunch" (id 5) and "Intranet move" (id 6).
- The table's columns `task` and `budget` have a stored technical name; `description`, `target`, `progress`, `comments` and `proofed` still have the automatic names `column_2` to `column_6`.
- `reader` has a read-only share of application 1. `outsider` has no access to it.

All requests send `OCS-APIRequest: true` and `Accept: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`. The import body is `request-import-with-rows.json`: the export from 01 wrapped as `{"manifest": {...}}`.

## Requests and responses

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `GET contexts/1/manifest?rows[]=customer-projects` | `admin` | 200 | six rows under `rows.customer-projects`, each `{uuid, cells}`, cells by column name, empty cells left out |
| 02 | `GET contexts/1/manifest?rows[]=no-such-table` | `admin` | 400 | "Rows can only be exported for tables of the manifest, not: no-such-table" |
| 03 | `GET contexts/1/manifest?rows[]=customer-projects` | `reader` | 403 | "User reader cannot manage context 1" |
| 04 | `GET contexts/1/manifest?rows[]=customer-projects` | `outsider` | 404 | empty body, no file |
| 05 | `POST contexts/1/manifest/import` | `reader` | 403 | "User reader cannot manage context 1"; nothing written |
| 06 | `POST contexts/1/manifest/import`, after `admin` deleted row 5 | `admin` | 400 | "The row has 3 invalid values."; nothing written |
| 07 | the same import again | `admin` | 400 | the same |
| 08 | `POST manifest/import` (new application) | `outsider` | 200 | new application 3 with table 3; `rows: {"inserted": 1, "kept": 5, "unresolved": []}` |

## What this shows

- The export takes a list of tables and writes their rows by uuid, with cells keyed by column name (01).
- An unknown table in the list is refused (02).
- A reader gets 403 and someone without access 404, on export and import.

## What it shows that does not work yet

- **The row import fails on a table whose columns carry automatic names.** 06 is refused with "The row has 3 invalid values." The export names the columns `description`, `target` and `progress` by a name derived from the title, but the row write looks columns up by their stored name, which is still `column_2`, `column_3` and `column_4`. Those are exactly the three invalid values. A table made in the manifest has stored names (table 3 below has them all), so the round trip only works for tables the manifest created. Either the export must store the names it derives, or the row import must map the manifest's names to columns the same way the structure import does.
- **A copy on the same instance gets almost no rows.** In 08 `outsider` imports the manifest as a new application. Five of the six rows count as `kept`, because their uuids already exist, in `admin`'s table 1. Only the row `admin` deleted in 06 is inserted, into `outsider`'s table 3. The new application therefore has one row, and `outsider` is told five rows were kept that it cannot see. This matches the question in the insight note: "missing" has to mean missing in the target table, or a copy needs new uuids.
