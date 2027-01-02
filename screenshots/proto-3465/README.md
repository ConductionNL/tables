# Proof for #3465: rename context to application

This issue renames database tables and classes without changing behaviour, so the proof is the database after the migration and the unchanged API, not screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3465-rename-context-to-application`, head e193b44) installed from source, on SQLite. The instance had run later prototype branches before, so `appinfo/info.xml` was set to the installed version locally; that change is not committed. The migration itself ran when the instance was upgraded to the #3466 branch, which is built on this one.

## The database after the migration

`database-tables.txt` lists the application tables and their row counts, read straight from the SQLite file:

- All seven tables are now `oc_tables_applications_*` (application, menu_item, navigation, page, page_content, rel_application_node, widget). No `oc_tables_contexts_*` table is left.
- The rows the instance had before the upgrade are all there: five applications (made by the earlier prototype runs on this instance), with their pages, widgets, menu items and nodes.
- The latest three migrations of the app are listed too.

This instance upgraded from a 3.0 development version, not from 2.x, so it does not stand in for the upgrade test from 2.x that the issue asks for.

## The API after the migration

All requests send `OCS-APIRequest: true`, `Accept: application/json` and, with a body, `Content-Type: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`. `reader` has a read-only share of application 1; `outsider` has no access to it.

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `GET contexts` | `admin` | 200 | application 1, "Project desk" |
| 02 | `GET contexts/1` | `admin` | 200 | application 1 with its nodes and pages |
| 03 | `GET contexts/1` | `reader` | 200 | readable through the share |
| 04 | `GET contexts/1` | `outsider` | 404 | |
| 05 | `PUT contexts/1` `{"name": "Hijacked"}` | `reader` | 403 | refused |
| 06 | `PUT contexts/1` with a description | `admin` | 200 | saved |
| 07 | `POST contexts` "Sales desk" | `admin` | 200 | application 6 created in the renamed tables |
| 08 | `DELETE contexts/6` | `admin` | 200 | deleted; the application table holds five rows again |

## What this shows

- The tables are renamed in place and keep their rows and ids.
- Reading, writing, creating and deleting applications work as before, and the permission answers (200, 403, 404) are the same as on the context routes before the rename.

## What it does not show

- The upgrade test from 2.x: no 2.x instance was available here.
- The class renames have no outside effect to record; their proof is the unit suite named in the insight note.
