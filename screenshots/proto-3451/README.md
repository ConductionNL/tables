# Proof for #3451: import a manifest with a preview of the changes

This issue is API only, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3451-manifest-import`, head a1d55d5) installed from source, on SQLite.

## Setup

- Application 1, "Project desk", owned by `admin`, with the table "Customer projects" made from the `todo` template (six columns). The same setup as `screenshots/proto-3450/` on the #3450 branch.
- `reader` has a read-only share of application 1. `outsider` has no access to it.
- The incoming manifest is the #3450 export of application 1 with two edits: the column `task` is renamed "Task name", and a number column `budget` is added. The request body is `request-add-column.json`.

All requests are `POST` and send `OCS-APIRequest: true`, `Accept: application/json` and a JSON body `{"manifest": {...}}`, plus `"delete": true` where noted. Paths are below `/ocs/v2.php/apps/tables/api/2`.

## Requests and responses

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `contexts/1/manifest/preview` | `admin` | 200 | `task`: change (title); `budget`: create; the rest keep; page and menu keep |
| 02 | `contexts/1/manifest/preview` | `reader` | 403 | "User reader cannot manage context 1" |
| 03 | `contexts/1/manifest/preview` | `outsider` | 404 | empty body, no file |
| 04 | `contexts/1/manifest/import` | `reader` | 403 | "User reader cannot manage context 1"; nothing written |
| 05 | `contexts/1/manifest/import` | `admin` | 200 | `{"tables": {"customer-projects": 1}, "menuSkipped": []}` plus the plan |
| 06 | `contexts/1/manifest/preview`, same manifest again | `admin` | 200 | `task` now keep; `budget` still change (settings), see below |
| 07 | `contexts/1/manifest/preview` with `request-invalid.json` | `admin` | 400 | the schema errors, one per missing section and wrong field |
| 08 | `contexts/1/manifest/preview` without the column `comments`, `delete: true` (`request-without-comments-delete.json`) | `admin` | 200 | `comments`: absent |
| 09 | `contexts/1/manifest/import`, same manifest without `delete` | `admin` | 200 | nothing deleted: `comments` is still in the table (`12-columns-after-import.json`) |
| 10 | `manifest/preview` (new application) | `outsider` | 200 | everything create |
| 11 | `manifest/import` (new application) | `outsider` | 200 | new application 2 with its own table 2, owned by `outsider` |

`12-columns-after-import.json` is the column list of application 1 after the imports: `task`, `description`, `target`, `progress`, `comments`, `proofed`, `budget`.

## What this shows

- The dry run lists create, change, keep and absent per table, column, page and menu item.
- The import creates the missing column and renames the changed one in place.
- Nothing is deleted without `delete: true` (09).
- A reader gets 403 on both preview and import; someone without access gets 404.
- Any account can import a manifest as a new application of its own (10, 11).

## What it shows that does not work yet

- An imported column with empty settings never previews as keep. After 05, the export of application 1 shows `budget` with `"settings": {}`, exactly as imported, yet 06 still plans `change` with `settings`. The preview compares the incoming settings against stored settings that carry defaults the export leaves out. A hand-written or edited manifest therefore never converges to all keep, and every import rewrites the column.
- The 400 for an invalid manifest (07) has an empty OCS `meta.message`; the reason is only in `data.message`.
