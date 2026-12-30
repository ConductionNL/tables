<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Coverage of the app builder journeys

Which use case and which journey is tested where. How to run the tests is in [README.md](README.md).

## The two use cases

| Use case | Example | Tables | Pages |
|---|---|---|---|
| Case management | `templates/applications/case-management` | Case types (lookup), Cases | Home (header, open cases, list, chart), Case (detail), New case (form, three steps), Case type (detail with related cases) |
| Asset management | `templates/applications/asset-management` | Locations (lookup), Assets | Home (header, total value, cards, chart, map), Asset (detail), New asset (form, three steps), Location (detail with the assets kept there) |

The journeys are the same for both. What differs per use case is data, not code: `tests/postman/use-cases.json` for Newman (the collection runs once per entry) and `USE_CASES` in `playwright/support/journeys.ts` for Playwright (every journey spec loops over it at 1280 and at 360 pixels wide).

Roles: the **builder** owns the application. The **user** is in a group the application is shared with, and that group can write the main table. The **reader** has the application read only and is not in that group. The **outsider** has no share.

## Journeys

| # | Journey and its steps | Newman folder | Playwright |
|---|---|---|---|
| J1 | Builder creates the application from the example: the examples are offered, the example is picked and named, the application opens on its Home page with the widgets, tables, pages and example rows of the example. Refused: an unknown example, a call without sign-in. | 1 Builder creates the application from the example | `journey-builder.spec.ts` "creates the application from the example and lands on its Home page", "the navigation shows a visible Create application entry" |
| J2 | Builder checks and extends the data model: the columns by technical name, a column added, changed and removed, a lookup row added. Refused: a column without a title, a value outside the limits of its column. | 2 Builder checks and extends the data model | Left out of the journey specs, see below |
| J3 | Builder designs pages and widgets: the start, detail and form pages of the example, a new page with a header, a figure, a chart and a list, the page limited to a group. Refused: a map without coordinates (naming the setting), a figure over a column the source does not have, a group that does not exist; a refused save changes nothing. | 3 Builder designs pages and widgets | `journey-builder.spec.ts` "adds a page with a header, and it stays after a reload"; the widget dialog against the server for every widget type, a failed save and leaving with unsaved work: `context-widget-dialog-checks.spec.ts` |
| J4 | Builder shares the application read only with the reader and with the group of the user, and gives the group write rights on the main table. Refused: a share with an account that does not exist. | 4 Builder shares the application | Done through the API in `setUpJourney` |
| J5 | User works with the rows: sees the application and the page of the group, reads the Home page (figure, chart, list), fills in the form, opens a row on its detail page, adds a row linked to a lookup row, edits it, unlinks and links it again, filters on the link, searches, counts per group as the chart does, follows related rows, deletes a row. Refused: a row without its mandatory title, a link to a row that does not exist, a filter on an unknown column, a row in the read-only lookup table, a change of a page. | 5 User adds, edits, links and deletes rows | `journey-user.spec.ts`; the same steps on a hand-made application with every column type: `context-example-walk.spec.ts` (search, form to detail page with defaults, detail page reads its own table, related row) |
| J6 | Reader reads and is refused every change: sees the application without the page of the group, also not at its address, reads rows, opens a row read only, is told on the form that it cannot be sent. Refused: add, edit and delete a row, change a page, rename, export or share the application. | 6 Reader reads and is refused every change | `journey-reader.spec.ts` |
| J7 | An account without a share sees nothing: not in the list, application, rows, row create and application file refused. | 7 Someone without a share has no access | `journey-reader.spec.ts` "an account without a share is told the application cannot be found" |
| J8 | Builder exports the application and it is imported as a copy: manifest with rows, preview, import as a new application with its pages and own tables and the rows, the application file downloaded, an application file previewed and imported. Refused: rows of a table the application does not have, an import without a manifest or without a file. In the browser the file is downloaded by the builder and imported by another account, and the copy opens. | 8 Builder exports the application and imports it as a copy | `journey-builder.spec.ts` "downloads the application file, and another account imports it as a copy", "the copy on another account holds the rows of the original" |
| J9 | Clean-up: the applications and tables of the run are deleted, so the run repeats on the same instance. | 9 Clean-up | `afterAll` of every journey spec |

## Expected failures

Marks that a fix has since turned green were removed again: #1377 (file name), #1381 (row update by column id), and the #1378 steps for search, opening the new row after the form and following a related row, all fixed on `proto/integration` on 30 December 2026.

A step that an open defect story breaks asserts the correct behaviour. In Newman it shows as a skipped test named `expected failure #<story>: ...` and passes on its own once the fix lands. In Playwright it is a `test.fail` with the story number; once the fix lands Playwright reports it as passing unexpectedly, and the mark is removed.

| Story | Step | Where |
|---|---|---|
| #1363 | Deleting a column answers 500 on PostgreSQL, so the column stays | Newman 2 |
| #1369 | A copy imported from the application file by another account holds no rows | `journey-builder` |
| #1371 | The navigation has no visible "Create application" entry | `journey-builder` |
| #1374 | A figure over a column its source does not have is saved | Newman 3 |
| #1375 | A card opens a row dialog instead of the detail page, also for a reader (asset management); the form is offered to a reader and refused at Submit | `journey-user`, `journey-reader` |
| #1378 | The column default is not stored when a row is created through api/2 without it | Newman 5 |
| new | A call to api/2 without sign-in answers 500, not 401; a share with an account that does not exist is accepted | Newman 1, 4 |

## Acceptance paths of the plan

How the seven acceptance paths of `Plan/08-testing-and-acceptance.md` are covered. The journeys walk the paths as a whole; the specs that existed already go deep per feature, and are not repeated.

| # | Path | Journeys | Specs that already cover it |
|---|---|---|---|
| 1 | An application with a technical name, at its own address, its menu, first page; navigation on a phone | J1, J3, J7 at 360 px | `context-navigation`, `context-grid-pages` |
| 2 | Pages of every type, every widget type configured | J3 (header, figure, chart, list, refused map) | one spec per widget: `context-stat-widgets`, `context-chart-widgets`, `context-map-widget`, `context-object-table`, `context-related-rows`, `context-link-widgets`, `context-tabs-widget`, `context-container-widget`, `context-image-widget`, `context-video-widget`, `context-page-filter`, `context-form-page`, `context-detail-page`, `context-settings-page` |
| 3 | Data model with relations both ways, files, uuids, formats; JSON Schema export; import on a second instance | J2, J5 (relation both ways), J8 | `column-*.spec.ts`, `tables-import-export-scheme` |
| 4 | Server-side filter, sort, search and paging; counts and sums | J5 | `tables-server-paging`, `context-stat-widgets` |
| 5 | Detail page with files, audit trail, relations and lock; two users see the lock | J5 (detail page, related rows) | `detail-page-audit-lock`, `detail-page-sidebar-relations`, `detail-page-sidebar-editor` |
| 6 | Menu entry, page and widget limited to a group | J3, J5, J6 | `visibility`, `visibility-editor` |
| 7 | Export an application and open it elsewhere | J8 | none before these journeys |

## Left out, and why

- **The data model in the browser (J2).** Adding and changing columns in the browser is covered per column type by the `column-*.spec.ts` specs; the journey walks the data model through the API.
- **Sharing in the browser (J4).** The share dialog of an application sets rights per table for every receiver at once (finding F22 of the use case test), so a reader and a writing user cannot be set side by side there. The journeys share through the API, with a table share for the writing group, and test what each role then sees.
- **A second instance.** Importing on another instance and the JSON Schema round trip of path 3 need two Nextclouds; the journeys import on the same instance, as another account.
- **Generating an installable app.** Dropped from the plan on 18 December 2026; the application file of J8 replaces it.
- **The 100,000 row benchmark.** Measured by `tests/benchmark`, not by a journey.
- **Public forms, settings pages, locks and the audit trail.** Not part of the two examples; covered by `public-form`, `context-settings-page` and `detail-page-audit-lock`.
- **Every widget type in a journey.** The journeys use the widgets the examples ship and add a few; each widget type has its own spec.
