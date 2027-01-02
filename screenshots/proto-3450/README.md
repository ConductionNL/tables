# Proof for #3450: export an application as a manifest

This issue is API only, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3450-manifest-export`, head f596a40) installed from source, on SQLite.

## Setup

- `admin` created the table "Customer projects" from the `todo` template (`POST /ocs/v2.php/apps/tables/api/2/tables`).
- `admin` created the application "Project desk" with that table as a read-only node (`POST /ocs/v2.php/apps/tables/api/2/contexts`). The application got id 1 and its default start page.
- `admin` shared the application with the user `reader` for reading (`POST /index.php/apps/tables/api/1/shares`, `nodeType: context`).
- The user `outsider` has no access to the application.

## Requests and responses

All requests send `OCS-APIRequest: true` and `Accept: application/json`.

| Request | User | Status | File |
| --- | --- | --- | --- |
| `GET /ocs/v2.php/apps/tables/api/2/contexts/1/manifest` | `admin` (owner) | 200 | `manifest-owner.json` |
| `GET /ocs/v2.php/apps/tables/api/2/contexts/1/manifest` | `reader` (shared, read only) | 403, "User reader cannot manage context 1" | `manifest-reader.json` |
| `GET /ocs/v2.php/apps/tables/api/2/contexts/1/manifest` | `outsider` (no access) | 404, empty body | none |
| `GET /ocs/v2.php/apps/tables/api/2/contexts/1/scheme/export` | `admin` | 200 | `scheme-export-owner.json` |

The reader can still open the application itself (`GET .../api/2/contexts/1` answers 200 for `reader`); only the manifest export needs the manage permission.

## What the owner's manifest shows

- `format` is `nextcloud-tables-application` and `formatVersion` is 1.
- The application, the table and the page are named by slug: `project-desk`, `customer-projects`, `dashboard`. The slugs are derived from the titles at export time.
- The six columns of the template are named by technical name (`task`, `description`, `target`, `progress`, `comments`, `proofed`), not by database id.
- The node entry names the table by slug and keeps its permission (`permissions: 1`).
- The existing scheme export still answers 200 for the same application.

## What it shows that does not work yet

- The start page's content list is lost. The scheme export has `content: {"1": {"order": 10, "node_rel_id": 1}}` on the start page, which says the table is shown there. The manifest has no equivalent, so an import cannot rebuild which tables the start page shows, or their order.
- The default start page widget of type `tables` has `source: null` in both exports. That widget shows the start page's content list, so without that list the exported widget points at nothing.
- The menu entry for the start page has `title: null`, so an importer has to fall back to the page's own (also empty) title.
