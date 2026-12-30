# Proof for #3459: import a buildiq application package

This issue is API only, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3459-buildiq-manifest`, head 3fbb76a) installed from source, on SQLite. The instance had run later prototype branches before, so `appinfo/info.xml` was set to the installed version locally for the recording; that change is not committed.

## Setup

- The package is the test fixture `tests/unit/res/manifest/buildiq-example-package.json`: a buildiq application "Permit desk" with the schemas `Applicant` and `PermitRequest`, five pages and three menu entries.
- The request body is `request-buildiq-package.json`: `{"source": "buildiq", "manifest": <the package>}`.
- The requests are made by `outsider`, an ordinary account without any shares: importing as a new application needs no rights beyond an account.

All requests send `OCS-APIRequest: true`, `Accept: application/json` and `Content-Type: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`.

## Requests and responses

| # | Request | Status | What the response says |
| --- | --- | --- | --- |
| 01 | `POST manifest/preview` with the package | 200 | the plan (everything create) and `dropped`: one entry per item Tables cannot take, with its path and the reason |
| 02 | `POST manifest/import` with the package | 200 | new application 4 with tables `applicants` (4) and `permit-requests` (5) |
| 03 | `POST manifest/preview` with `source: "nocode"` (`request-unknown-source.json`) | 400 | "Unknown manifest source nocode" |
| 04 | `GET contexts/4/manifest` | 200 | the imported application as a Tables manifest |

## What this shows

- The package is converted and imported as a new application owned by the requester (02, 04): two tables, their columns with types (`text`, `selection`, `number`, `datetime`, `relation`), and a menu with the start page and one entry per table.
- What Tables cannot take is listed, never dropped silently (01): an object property, a list of relations, a relation to a schema outside the package, detail and custom pages, the settings menu entry, the dependencies and the flows.
- An unknown source is refused (03).

## What it shows that does not work yet

- Importing the same package a second time makes another new application (application 5). There is no way to update the application made by the first import from a newer package, because this route always creates.
- The menu items of the imported application have no title (04: `title: null` on all three). Buildiq menu labels are translation keys (`permitdesk.menu.requests`), which the converter cannot resolve, so the menu falls back to the table titles. The issue should say whether the converter looks the keys up in the package's translations or uses the page title.
- The application icon is `star`: the package names no icon Tables knows, and the converter does not say in `dropped` that it fell back.
- A camelCase property becomes a lowercase technical name without its word boundary: `decisionDate` turns into `decisiondate`. `decision_date` would keep it readable.
