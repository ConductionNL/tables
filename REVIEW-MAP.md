# Review map of the app builder prototype, 30 December 2026

## Head

- Repository and branch: `ConductionNL/tables`, branch `proto/review-2026-12-31`, commit 0f394e2e8 ("style(e2e): legal comment headers in the new Playwright specs"). The branch is a fixed snapshot of `proto/integration`; where this map says "integration", it means this branch.
- Compared with: `proto/base` at 05d679b08.
- Size: 964 changed files (`git diff --name-only origin/proto/base origin/proto/review-2026-12-31`), 740 commits that are not merges. The first version of this map was made at fd7429c92 (891 files, 661 commits); 79 commits landed after it. They are marked "new since fd7429c92" in the sections.
- Since the map was made, two commits landed (head e5663984e): the contact column (#3442) accepts any vCard UID through `lib/Helper/UidHelper.php`, shared with the calendar column (#3441), with tests. These files are now in the sections of #3441 and #3442.
- #3461 and #3463 (generating an installable app) were cut from the branch on 31 December 2026 in 8b5a0d01c and 3fbefd91e. Five commits that came in through their branches stay, because they fix shared code other issues use: see "Fixes where prototypes meet".
- Test state, local, Nextcloud 35.0.4 with PostgreSQL 16, all on 7f9aa9ce8 (the head of `proto/review-2026-12-31`: the mapped commit 0f394e2e8 plus four fix commits, 9ba00c60e, ce96d023c, 8c07e6d0a and 7f9aa9ce8, which are not in the sections below):
  - Playwright, whole suite, 1 worker: 337 passed, 1 failed of 338. The failure was `application-shell.spec.ts:51` (#3476): the first "Edit application" in the shell did not open the editor. Fixed in 91147921b, now the head of the snapshot; on that commit the shell spec and 153 related tests pass (the whole suite was not rerun).
  - Unit suite: 3,814 tests, 0 failures.
  - psalm: 0 issues. Lint (`npm run lint`): clean.
  - Newman: 351 passed, 0 failed.
  - Not run: Behat, SQLite, MySQL, other Nextcloud versions.
  - The four fix commits: a file cell of an imported row is written back by its file id (#3421, #3452); stale specs for acceptance paths 2 and 5 and the list page; a tabs widget keeps its open tab when the page goes into edit mode (#3471).

## How to read this map

- One section per upstream issue of nextcloud/tables that has code on `proto/review-2026-12-31`, in the suggested review order.
- A file is listed under an issue when a commit of that issue's prototype branch changed it. That is the evidence, read from the branches with `git log`, not from file names. Where a branch carries commits of another issue (the roadmap page type of #3475 on the #3476 branch, the manifest fixes of fork PR #163, the files tab on an acceptance path branch), the commit subject and the fork pull request decide, and the section says so.
- "From a fix commit on integration" means the file was changed only by a commit made directly on integration after the merge, and the commit's subject names the feature.
- "(inferred)" marks an attribution that is a reading of the file or commit, not something a branch or commit message states.
- "Shared with #x" means the prototype branches of both issues changed the file. Cut the upstream pull requests in review order: the later one adds its hunks on top of the earlier one.
- Files that more than six issues change (routes, OpenAPI output, `info.xml`, `ResponseDefinitions.php`, the widget type registry and the like) are listed once, under "Only on integration", hub files. Each issue section names the hub files it touches.
- Screenshot folders are counted, not listed file by file.
- "Fix commits on integration after the merge" are commits made directly on integration, on no prototype branch. Where a branch got the same fix as a cherry-pick, the section says so.
- "Depends on" is taken from the branch stacking (which branch a prototype was built on), from files both branches change, and from the prototype's own notes.

## Suggested review order

Foundations first. Each step only needs the steps above it.

1. Rename and routes: #3465, then #3466 and #3464. Every other issue on integration already uses the renamed `Application*` classes and tables (#3465 touches 75 files and its fix commits on integration renamed the classes the other prototypes added), so the upstream pull requests can only be cut against the new names once this has landed.
2. Data layer: #3467 (column update and delete), the column types #3420, #3421, #3441, #3442 (they share the column type wiring), then the row features #3439 (audit) and #3440 (locks), which conflict with each other in `RowOCSController`, migrations and `info.xml`.
3. Reading rows: #3422 (data widget on the rows listing, with the `NcTable` and `NcPagination` copies), #3429 (store), #3430 (server paging, stacked on #3422), #3424 (benchmark), #3470 (data adapter, needs #3467).
4. Widgets: #3479 (widget dialog and column guard; the widget issues change the same widget files, inferred), then #3425, #3426, #3427, #3428, then #3431 (aggregate), #3432 and #3433 (stacked on #3431), then #3445, #3446, #3447 (stacked in that order on #3422), then #3473 (stages).
5. Application settings and visibility: #3443, then #3449 and #3471 (both stacked on it; #3471 keeps a user's own grid layout in the application preferences of #3443); #3444 (stacked on #3427), then #3453 (stacked on it).
6. Detail and form pages: #3434 (design note), #3435, #3448 (stacked on #3435), #3436 (stacked on #3448), #3455 and #3456 (both stacked on #3436), #3437 (stacked on #3435), #3438 (stacked on #3437).
7. Application shell and page types: #3476 (stacked on #3466), then #3475, whose roadmap page type was built on the #3476 branch and uses its page `settings` column.
8. Moving applications: #3450, #3451, #3452 (stacked in that order), then #3457 and #3458 (stacked on #3452), #3459 (stacked on #3451).
9. Acceptance paths: #3423 last. Its Playwright specs walk most of the issues above.

Within a step, the order follows the branch stacking. Issues in different steps that do not stack on each other (for example #3424 and #3428) can be reviewed in parallel.

## #3465 Rename context to application in the database and the code

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3465-rename-context-to-application`, fork PR #104
- Depends on: nothing. Every other issue on integration uses the renamed classes and tables (`Application*`, `tables_applications_*`), so this lands first, or each later pull request has to be written against the old names.
- Open points: none known. The rename was finished on integration after the merge (the classes the other prototypes added, and `tables_context_settings`); those commits are listed below and belong in this pull request.

Backend:

- `lib/Command/ListContexts.php`
- `lib/Command/ShowContext.php`
- `lib/Controller/ApplicationPreferencesController.php` (shared with #3443; from a fix commit on integration)
- `lib/Controller/ApplicationSettingsController.php` (shared with #3443; from a fix commit on integration)
- `lib/Controller/ContextController.php` (shared with #3443, #3470)
- `lib/Controller/NavigationController.php`
- `lib/Db/Application.php`
- `lib/Db/ApplicationMapper.php` (shared with #3475)
- `lib/Db/ApplicationNavigation.php`
- `lib/Db/ApplicationNavigationMapper.php`
- `lib/Db/ApplicationNodeRelation.php`
- `lib/Db/ApplicationNodeRelationMapper.php`
- `lib/Db/ApplicationSetting.php` (shared with #3443; from a fix commit on integration)
- `lib/Db/ApplicationSettingMapper.php` (shared with #3443; from a fix commit on integration)
- `lib/Db/ApplicationTables.php`
- `lib/Db/Context.php`
- `lib/Db/ContextMapper.php` (shared with #3435, #3455)
- `lib/Db/ContextNavigation.php`
- `lib/Db/ContextNavigationMapper.php`
- `lib/Db/ContextNodeRelation.php`
- `lib/Db/ContextNodeRelationMapper.php`
- `lib/Db/MenuItemMapper.php` (shared with #3453)
- `lib/Db/PageContentMapper.php`
- `lib/Db/WidgetMapper.php` (shared with #3453)
- `lib/Listener/LoadAdditionalEntriesListener.php`
- `lib/Listener/ReceiverCleanupListener.php`
- `lib/Listener/UserDeletedListener.php` (shared with #3457)
- `lib/Middleware/PermissionMiddleware.php` (shared with #3439, #3467)
- `lib/Service/ApplicationPreferencesService.php` (shared with #3443; from a fix commit on integration)
- `lib/Service/ApplicationService.php` (shared with #3475)
- `lib/Service/ApplicationSettingsService.php` (shared with #3443; from a fix commit on integration)
- `lib/Service/GraphQLService.php` (inferred)
- `lib/Service/MenuService.php` (shared with #3444, #3453)
- `lib/Service/PermissionsService.php` (shared with #3453)
- `lib/Service/ShareService.php` (shared with #3438)
- `lib/Service/TableService.php` (also changed by 5d1aae9ae, see "Fixes where prototypes meet")
- `lib/Service/ViewService.php`
- `lib/Service/WidgetService.php` (shared with #3427, #3453, #3479)
- `lib/ShareReview/ShareReviewSource.php`
- `lib/UserMigration/TablesMigrator.php` (shared with #3443, #3455)

Migrations:

- `lib/Migration/FixApplicationNodesWithoutPermissions.php`
- `lib/Migration/FixContextsDefaults.php` (from a fix commit on integration)
- `lib/Migration/TableRenames.php` (from a fix commit on integration)
- `lib/Migration/Version3000Date20261218000000.php`
- `lib/Migration/Version3000Date20261229100000.php` (from a fix commit on integration)
- `lib/Migration/Version3000Date20261230100000.php` (from a fix commit on integration)

Tests:

- `tests/integration/features/APIv2.feature` (from a fix commit on integration)
- `tests/unit/Controller/ApplicationPreferencesControllerTest.php` (shared with #3443; from a fix commit on integration)
- `tests/unit/Controller/ApplicationSettingsControllerTest.php` (shared with #3443; from a fix commit on integration)
- `tests/unit/Controller/ContextControllerNodeInputTest.php` (shared with #3470)
- `tests/unit/Controller/ContextControllerSlugTest.php` (from a fix commit on integration)
- `tests/unit/Controller/ContextControllerTest.php`
- `tests/unit/Database/PreRenameApplicationTables.php` (from a fix commit on integration)
- `tests/unit/Db/ApplicationMapperSlugTest.php` (inferred)
- `tests/unit/Db/ContextMapperSlugTest.php` (inferred)
- `tests/unit/Db/ContextMapperTeamShareTest.php`
- `tests/unit/Db/ContextMapperTest.php` (shared with #3435)
- `tests/unit/Db/ContextNodeRelationMapperLockTest.php`
- `tests/unit/Db/ContextSlugTest.php` (from a fix commit on integration)
- `tests/unit/Db/PageTest.php` (shared with #3435, #3437, #3455, #3456)
- `tests/unit/Listener/ReceiverCleanupListenerTest.php`
- `tests/unit/Listener/UserDeletedListenerTest.php` (shared with #3457)
- `tests/unit/Middleware/PermissionMiddlewareTest.php` (shared with #3431, #3433, #3439, #3467)
- `tests/unit/Migration/FixApplicationNodesWithoutPermissionsTest.php`
- `tests/unit/Migration/Version2500Date20261109000000Test.php` (from a fix commit on integration)
- `tests/unit/Migration/Version2500Date20261109010000Test.php` (from a fix commit on integration)
- `tests/unit/Migration/Version2500Date20261109030000Test.php` (from a fix commit on integration)
- `tests/unit/Migration/Version3000Date20261215000000BackfillTest.php` (from a fix commit on integration)
- `tests/unit/Migration/Version3000Date20261218000000Test.php`
- `tests/unit/Migration/Version3000Date20261230100000Test.php` (from a fix commit on integration)
- `tests/unit/Service/ApplicationPreferencesServiceTest.php` (shared with #3443; from a fix commit on integration)
- `tests/unit/Service/ApplicationSettingsServiceTest.php` (shared with #3443; from a fix commit on integration)
- `tests/unit/Service/GraphQLServiceTest.php` (inferred)
- `tests/unit/Service/MenuServiceLockTest.php` (shared with #3453)
- `tests/unit/Service/MenuServiceWritesTest.php` (shared with #3453)
- `tests/unit/Service/PermissionsServiceTest.php`
- `tests/unit/Service/ShareServiceTest.php` (shared with #3438)
- `tests/unit/Service/TableServiceAuditLogTest.php`
- `tests/unit/Service/TableServiceEnhanceForUserTest.php` (from a fix commit on integration; also changed by 5d1aae9ae, see "Fixes where prototypes meet")
- `tests/unit/Service/TableServiceFindAllTest.php`
- `tests/unit/Service/ViewServiceAuditLogTest.php`
- `tests/unit/Service/ViewServiceFindSharedViewsTest.php`
- `tests/unit/Service/WidgetServiceTest.php` (shared with #3479)
- `tests/unit/ShareReview/ShareReviewSourceTest.php`
- `tests/unit/TablesMigratorTest.php` (shared with #3443)
- `tests/unit/bootstrap.php` (from a fix commit on integration)

Docs, data and screenshots:

- `screenshots/proto-3465/` (10 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Db/PageMapper.php`, `lib/Service/ContextService.php`, `lib/Service/PageService.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 6a360e3ae | refactor(applications): rename the context classes in the merged prototypes ahead of 3465 |
| fdfeb8122 | test(migrations): run the pre-rename migration tests against the old table names |
| 8e39f6e11 | refactor(db): rename tables_context_settings to tables_applications_settings |
| 61b22c612 | refactor(settings): name the settings classes after applications |
| e4c02b38f | refactor(preferences): name the preferences classes after applications |

Tests that cover it:

- Unit (PHP): ApplicationPreferencesControllerTest, ApplicationSettingsControllerTest, ContextControllerNodeInputTest, ContextControllerSlugTest, ContextControllerTest, PreRenameApplicationTables, ApplicationMapperSlugTest, ContextMapperSlugTest, ContextMapperTeamShareTest, ContextMapperTest, ContextNodeRelationMapperLockTest, ContextSlugTest, PageTest, ReceiverCleanupListenerTest, UserDeletedListenerTest, PermissionMiddlewareTest, FixApplicationNodesWithoutPermissionsTest, Version2500Date20261109000000Test, Version2500Date20261109010000Test, Version2500Date20261109030000Test, Version3000Date20261215000000BackfillTest, Version3000Date20261218000000Test, Version3000Date20261230100000Test, ApplicationPreferencesServiceTest, ApplicationSettingsServiceTest, GraphQLServiceTest, MenuServiceLockTest, MenuServiceWritesTest, PermissionsServiceTest, ShareServiceTest, TableServiceAuditLogTest, TableServiceEnhanceForUserTest, TableServiceFindAllTest, ViewServiceAuditLogTest, ViewServiceFindSharedViewsTest, WidgetServiceTest, ShareReviewSourceTest, TablesMigratorTest, bootstrap
- Playwright: none of its own
- Newman: every folder uses the renamed tables indirectly; none tests the rename itself

## #3466 Api/2/applications routes, with api/2/contexts kept as aliases

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3466-application-routes`, fork PR #108 (stacked on #3465)
- Depends on: #3465 (branch base). #3476 is stacked on it.
- Open points: none known. Moving every frontend call site to `api/2/applications` and marking the 45 contexts operations deprecated was done on integration after the merge.

Backend:

- `build/openapi-deprecate-context-routes.php`
- `composer.json` (shared with #3420)
- `lib/Capabilities.php` (shared with #3421, #3438)
- `lib/Controller/MenuController.php` (shared with #3453)

Frontend:

- `src/modules/modals/ImportContextScheme.vue`
- `src/modules/navigation/partials/NavigationContextItem.vue` (shared with #3458)
- `src/store/store.js` (shared with #3435, #3437, #3453, #3456)

Tests:

- `tests/unit/CapabilitiesTest.php` (shared with #3438)
- `tests/unit/Controller/ApplicationRouteAliasesTest.php`
- `tests/unit/Controller/ContextRoutesDeprecatedOpenApiTest.php`

Docs, data and screenshots:

- `screenshots/proto-3466/` (11 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/routes.php`, `lib/Controller/ContextPageController.php`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 415be4e65 | feat(applications): every context route also answers under api/2/applications |
| cfe127bff | test(applications): the route alias test checks every controller with context routes |
| 896124c39 | feat(rows): the slug row routes answer under api/2/applications too |
| bf4895b55 | refactor(frontend): call api/2/applications at every remaining call site |
| 829344df6 | docs(openapi): mark the api/2/contexts operations deprecated |

Commits of the prototype branch dated 30 December (merged in the second round):

- 31ba7f308 docs(openapi): mark the api/2/contexts operations deprecated

Tests that cover it:

- Unit (PHP): CapabilitiesTest, ApplicationRouteAliasesTest, ContextRoutesDeprecatedOpenApiTest
- Playwright: none of its own
- Newman: "1 Builder creates the application from the example" (inferred from tests/COVERAGE.md)

## #3464 Upgrade existing applications to pages and slugs

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3464-application-upgrade-repair`, fork PR #144
- Depends on: #3465: the repair step reads the renamed application tables (fix 767e99203). The note on the issue also names the slugs of tables and applications, which are on `proto/base`.
- Open points: none known.

Migrations:

- `lib/Migration/Version3000Date20261228000000.php`

Tests:

- `.github/workflows/app-upgrade-mysql.yml`
- `tests/unit/Migration/Version3000Date20261228000000Test.php`
- `tests/upgrade/application-upgrade.sh`

Docs, data and screenshots:

- `screenshots/proto-3464/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 767e99203 | fix(migration): the menu repair of 3464 reads the renamed application tables |

Commits of the prototype branch dated 30 December (merged in the second round):

- e9bf03557 test(migration): node relations in the repair test carry their slug
- f616a0503 test(upgrade): check the automatic slugs of an upgraded application

Tests that cover it:

- Unit (PHP): Version3000Date20261228000000Test
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3467 Update and delete columns on api/2

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3467-column-update-delete`, fork PR #124 (reached integration through `proto/3470-save-schema`, which merged it)
- Depends on: nothing on integration. #3470 depends on it. The api/2 update routes for json and file columns (093f8e175) join it with #3420 and #3421.
- Open points: none known.

Backend:

- `lib/Controller/ApiColumnsController.php` (shared with #3420, #3421, #3441, #3442)
- `lib/Db/ColumnMapper.php` (shared with #3436)
- `lib/Dto/Column.php`
- `lib/Middleware/Attribute/RequirePermission.php`
- `lib/Middleware/PermissionMiddleware.php` (shared with #3439, #3465)
- `lib/Service/ColumnService.php` (shared with #3420, #3437, #3441, #3455, #3456)

Tests:

- `tests/unit/Controller/ApiColumnsControllerUpdateTest.php`
- `tests/unit/Db/ColumnMapperRelationLabelTest.php`
- `tests/unit/Middleware/PermissionMiddlewareTest.php` (shared with #3431, #3433, #3439, #3465)
- `tests/unit/Service/ColumnDeleteDatabaseTest.php`
- `tests/unit/Service/ColumnServiceAuditLogTest.php` (shared with #3437, #3455, #3456)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/routes.php`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 093f8e175 | feat(columns): api/2 update routes for json and file columns, and json in the capabilities |

Commits of the prototype branch dated 30 December (merged in the second round):

- 58e549911 fix(columns): find a relation's label column without LIKE on json
- ab4b481df fix(columns): a column create without baseNodeType is checked on its table
- 6239d2e11 fix(columns): a number setting that is no number is refused on update
- 1b01bd1d8 test(columns): delete a column with cells and a view entry on the server's database

Tests that cover it:

- Unit (PHP): ApiColumnsControllerUpdateTest, ColumnMapperRelationLabelTest, PermissionMiddlewareTest, ColumnDeleteDatabaseTest, ColumnServiceAuditLogTest
- Playwright: none of its own
- Newman: "2 Builder checks and extends the data model" (inferred from tests/COVERAGE.md)

## #3420 Json column type

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3420-json-column`, fork PR #107, and `proto/3420-json-schema`, fork PR #135 (the schema fragment, stacked on it)
- Depends on: nothing. Shares the column type wiring (`ApiColumnsController`, the column forms, `columnHandler.js`) with #3421, #3441 and #3442; whichever lands second adds its type next to the first.
- Open points: question from the prototype: should the view sort menu and a stored view sort refuse json columns.

Backend:

- `composer.json` (shared with #3466)
- `composer.lock`
- `lib/Constants/ColumnType.php` (shared with #3421)
- `lib/Controller/ApiColumnsController.php` (shared with #3421, #3441, #3442, #3467)
- `lib/Controller/ApiTablesController.php`
- `lib/Db/Column.php` (shared with #3421, #3441, #3442)
- `lib/Db/Row2Mapper.php` (shared with #3421, #3440)
- `lib/Db/RowCellJson.php`
- `lib/Db/RowCellJsonMapper.php`
- `lib/Helper/ColumnsHelper.php` (shared with #3421)
- `lib/Model/RowDataInput.php`
- `lib/Service/ColumnService.php` (shared with #3437, #3441, #3455, #3456, #3467)
- `lib/Service/ColumnTypes/JsonBusiness.php`
- `lib/Service/ColumnTypes/JsonSchemaCheck.php`
- `lib/Service/RowQueryResolver.php` (shared with #3421, #3432)

Frontend:

- `src/modules/main/partials/ColumnFormComponent.vue` (shared with #3421, #3441, #3442)
- `src/modules/main/partials/ColumnTypeSelection.vue` (shared with #3421, #3441, #3442)
- `src/modules/main/partials/editViewPartials/filter/FilterEntry.vue`
- `src/modules/modals/CreateColumn.vue` (shared with #3421, #3441, #3442)
- `src/modules/modals/EditColumn.vue` (shared with #3421, #3441, #3442)
- `src/shared/components/ncTable/mixins/columnHandler.js` (shared with #3421, #3441, #3442)
- `src/shared/components/ncTable/mixins/columnParser.js` (shared with #3421, #3441, #3442)
- `src/shared/components/ncTable/mixins/columnsTypes/json.js`
- `src/shared/components/ncTable/partials/TableCell.js` (shared with #3421, #3441, #3442)
- `src/shared/components/ncTable/partials/TableCellJson.vue`
- `src/shared/components/ncTable/partials/columnTypePartials/forms/JsonForm.vue`
- `src/shared/components/ncTable/partials/rowTypePartials/JsonForm.vue`
- `src/shared/utils/columnUtils.js`

Tests:

- `playwright/e2e/column-json.spec.ts`
- `tests/frontend/filterableColumns.test.mjs`
- `tests/unit/Controller/ApiTablesControllerSchemeTest.php`
- `tests/unit/Db/RowCellJsonMapperTest.php`
- `tests/unit/Helper/ColumnsHelperStorageTest.php`
- `tests/unit/Model/RowDataInputTest.php`
- `tests/unit/Service/ColumnServiceCreatePermissionTest.php`
- `tests/unit/Service/ColumnServiceJsonSchemaTest.php`
- `tests/unit/Service/ColumnTypes/JsonBusinessTest.php`
- `tests/unit/Service/ColumnTypes/JsonSchemaCheckTest.php`
- `tests/unit/Service/RowQueryResolverTest.php`

Docs, data and screenshots:

- `.scoper-production-dependencies`
- `screenshots/proto-3420/` (4 files)
- `screenshots/proto-3420-json-schema/` (1 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/routes.php`, `lib/Controller/RowOCSController.php`, `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 0b2adc682 | fix(api): the api/2 scheme export reads the table as the requesting user (inferred) |
| a06884267 | fix(api): a table scheme without emoji imports again (inferred) |
| 9940359dd | fix(filters): the view filter dialog does not offer a json column |
| 681013e72 | style(filters): the filterableColumns test uses the legal comment copyright header |
| 093f8e175 | feat(columns): api/2 update routes for json and file columns, and json in the capabilities |

Commits of the prototype branch dated 30 December (merged in the second round):

- 71279ecee docs(screenshots): requests and responses for the json column's JSON Schema
- 09bc2093d style(columns): json column class uses the legal comment copyright header
- cdd7a21bb fix(api): the api/2 scheme export reads the table as the requesting user
- 34d0e30fa fix(rows): an api/2 row update takes data keyed by column id
- 38dac64ff fix(api): a table scheme without emoji imports again
- ec50e9c3c fix(filters): the view filter dialog does not offer a json column
- 8e0df67b0 style(filters): the filterableColumns test uses the legal comment copyright header

Tests that cover it:

- Unit (PHP): ApiTablesControllerSchemeTest, RowCellJsonMapperTest, ColumnsHelperStorageTest, RowDataInputTest, ColumnServiceCreatePermissionTest, ColumnServiceJsonSchemaTest, JsonBusinessTest, JsonSchemaCheckTest, RowQueryResolverTest
- Frontend unit and component: filterableColumns.test.mjs
- Playwright: column-json.spec.ts
- Newman: no journey folder exercises it

## #3421 File column type

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3421-file-column`, fork PR #127
- Depends on: shares the column type wiring with #3420, #3441 and #3442, and `RowService`, `Row2Mapper` and `Api1Controller` with #3440. #3436 (files tab) and #3445 (file preview on a card) read its cells.
- Open points: API change made on integration: a file cell the reader may not open reads as `{"accessible": false}` instead of `null`. Open question: 403 or 404 for a file outside the user's folder.

Backend:

- `lib/Analytics/AnalyticsDatasource.php`
- `lib/Capabilities.php` (shared with #3438, #3466)
- `lib/Constants/ColumnType.php` (shared with #3420)
- `lib/Controller/Api1Controller.php` (shared with #3440)
- `lib/Controller/ApiColumnsController.php` (shared with #3420, #3441, #3442, #3467)
- `lib/Db/Column.php` (shared with #3420, #3441, #3442)
- `lib/Db/Row2Mapper.php` (shared with #3420, #3440)
- `lib/Db/RowCellFile.php`
- `lib/Db/RowCellFileMapper.php`
- `lib/Helper/ColumnsHelper.php` (shared with #3420)
- `lib/Service/ColumnTypes/FileBusiness.php`
- `lib/Service/RowQueryResolver.php` (shared with #3420, #3432)
- `lib/Service/RowService.php` (shared with #3438, #3440)

Frontend:

- `src/modules/detail/RowFiles.vue` (shared with #3436, #3442, #3448; from a fix commit on integration)
- `src/modules/detail/rowValues.js` (shared with #3436, #3442, #3448; from a fix commit on integration)
- `src/modules/main/partials/ColumnFormComponent.vue` (shared with #3420, #3441, #3442)
- `src/modules/main/partials/ColumnTypeSelection.vue` (shared with #3420, #3441, #3442)
- `src/modules/modals/CreateColumn.vue` (shared with #3420, #3441, #3442)
- `src/modules/modals/EditColumn.vue` (shared with #3420, #3441, #3442)
- `src/shared/components/ncContextResource/NcContextResource.vue`
- `src/shared/components/ncTable/mixins/columnHandler.js` (shared with #3420, #3441, #3442)
- `src/shared/components/ncTable/mixins/columnParser.js` (shared with #3420, #3441, #3442)
- `src/shared/components/ncTable/mixins/columnsTypes/file.js`
- `src/shared/components/ncTable/partials/TableCell.js` (shared with #3420, #3441, #3442)
- `src/shared/components/ncTable/partials/TableCellFile.vue`
- `src/shared/components/ncTable/partials/columnTypePartials/forms/FileForm.vue`
- `src/shared/components/ncTable/partials/rowTypePartials/FileForm.vue`

Migrations:

- `lib/Migration/Version3000Date20261224100000.php` (shared with #3437)
- `lib/Migration/Version3000Date20261229110000.php` (added in a merge commit)

Tests:

- `cypress/component/utils/cardOf.cy.js` (shared with #3445; from a fix commit on integration)
- `playwright/e2e/cells-without-access.spec.ts` (shared with #3442; from a fix commit on integration)
- `playwright/e2e/column-file.spec.ts`
- `playwright/support/commands.ts`
- `tests/unit/Db/RowCellFileMapperTest.php`
- `tests/unit/Service/ColumnTypes/FileBusinessTest.php`

Docs, data and screenshots:

- `screenshots/proto-3421/` (5 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `appinfo/routes.php`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 5c926d309 | feat(grid): a card shows the preview of the file in a file column |
| 824e453b1 | fix(files): a file cell write answers the shape a read gives |
| e4d023702 | docs(api): describe file cells without access and column defaults on row create |
| 0eaf4d937 | feat(file-column): a file the reader may not open reads as {accessible: false} |
| 0e6f7d522 | test(cells): a reader sees No access for a file and a contact, and the builder is warned |
| 4bd9be8cf | feat(applications): the share dialog says that files in rows need their own share |
| c127e4d0f | feat(cells): a file or contact cell the reader may not see says No access |
| 093f8e175 | feat(columns): api/2 update routes for json and file columns, and json in the capabilities |

Commits of the prototype branch dated 30 December (merged in the second round):

- 495325fe4 style: new files use the legal comment copyright header
- 20dd191a1 fix(files): a file cell write answers the shape a read gives
- f08f60ca6 test(tags): accept the current success toast class when creating a tag column
- 2b4dc440a feat(file-column): a file the reader may not open reads as {accessible: false}
- cbddae2e6 feat(applications): the share dialog says that files in rows need their own share

Tests that cover it:

- Unit (PHP): RowCellFileMapperTest, FileBusinessTest
- Frontend unit and component: cardOf.cy.js
- Playwright: cells-without-access.spec.ts, column-file.spec.ts
- Newman: no journey folder exercises it

## #3441 Calendar item column type

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3441-calendar-item-column`, fork PR #112
- Depends on: shares the column type wiring with #3420, #3421 and #3442 (most with #3442).
- Open points: none known. A malformed UID is now refused; the accepted UID is stricter than RFC 5545 allows only for whitespace and angle brackets, which a fix later relaxed (a7c2c6b79).

Backend:

- `lib/Controller/ApiColumnsController.php` (shared with #3420, #3421, #3442, #3467)
- `lib/Controller/CalendarItemController.php`
- `lib/Db/Column.php` (shared with #3420, #3421, #3442)
- `lib/Helper/UidHelper.php` (shared with #3442; from a fix commit on integration)
- `lib/Service/CalendarItemService.php`
- `lib/Service/ColumnService.php` (shared with #3420, #3437, #3455, #3456, #3467)
- `lib/Service/ColumnTypes/TextCalendarBusiness.php`
- `lib/Service/RowObjectSerializer.php` (shared with #3442)

Frontend:

- `src/modules/main/partials/ColumnFormComponent.vue` (shared with #3420, #3421, #3442)
- `src/modules/main/partials/ColumnTypeSelection.vue` (shared with #3420, #3421, #3442)
- `src/modules/modals/CreateColumn.vue` (shared with #3420, #3421, #3442)
- `src/modules/modals/EditColumn.vue` (shared with #3420, #3421, #3442)
- `src/shared/components/ncTable/mixins/columnHandler.js` (shared with #3420, #3421, #3442)
- `src/shared/components/ncTable/mixins/columnParser.js` (shared with #3420, #3421, #3442)
- `src/shared/components/ncTable/mixins/columnsTypes/textCalendar.js`
- `src/shared/components/ncTable/partials/TableCell.js` (shared with #3420, #3421, #3442)
- `src/shared/components/ncTable/partials/TableCellCalendarItem.vue`
- `src/shared/components/ncTable/partials/columnTypePartials/forms/TextCalendarForm.vue`
- `src/shared/components/ncTable/partials/rowTypePartials/TextCalendarForm.vue`
- `src/shared/utils/calendarItems.js`

Tests:

- `playwright/e2e/column-calendar-item.spec.ts`
- `tests/unit/Service/CalendarItemServiceTest.php`
- `tests/unit/Service/ColumnTypes/TextCalendarBusinessTest.php`
- `tests/unit/Service/RowObjectInputConverterTest.php` (shared with #3442)
- `tests/unit/Service/RowObjectSerializerTest.php` (shared with #3442)
- `tests/unit/Service/RowRelationExtenderDatabaseTest.php` (shared with #3440, #3442)
- `tests/unit/Service/RowServiceObjectShapeTest.php` (shared with #3440, #3442)

Docs, data and screenshots:

- `screenshots/proto-3441/` (10 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/RowOCSController.php`, `lib/ResponseDefinitions.php`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/RowOCSControllerTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 4b3e23b85 | fix(calendar-item-column): search matches the title and uid of a calendar item cell |
| a22a72fe6 | fix(columns): name the calendar and contact pickers by their column, and refuse a malformed UID as such |
| a7c2c6b79 | fix(columns): a calendar item column accepts any RFC 5545 UID up to the column length |
| 86d7a5aeb | test(columns): a calendar UID with spaces and angle brackets is stored, and the item shows as text |
| e5663984e | fix(columns): a contact column accepts any vCard UID up to the column length (new since fd7429c92) |
| 0f4542693 | test(columns): a contact column takes any vCard UID on a write, a row import and an application import (new since fd7429c92) |

Commits of the prototype branch dated 30 December (merged in the second round):

- cfc6851ee style: new files use the legal comment copyright header
- 3c79510f4 fix(calendar-item-column): search matches the title and uid of a calendar item cell
- f1b915015 fix(columns): name the calendar and contact pickers by their column, and refuse a malformed UID as such
- 324e87c7a fix(columns): a calendar item column accepts any RFC 5545 UID up to the column length
- 78845ef57 test(columns): a calendar UID with spaces and angle brackets is stored, and the item shows as text

Tests that cover it:

- Unit (PHP): CalendarItemServiceTest, TextCalendarBusinessTest, RowObjectInputConverterTest, RowObjectSerializerTest, RowRelationExtenderDatabaseTest, RowServiceObjectShapeTest
- Playwright: column-calendar-item.spec.ts
- Newman: no journey folder exercises it

## #3442 Contact column type

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3442-contact-column`, fork PR #114
- Depends on: shares the column type wiring with #3441 (14 files) and #3420, #3421. The prototype note asks that the cell resolver hooks of #3441 and #3442 become one list once both land.
- Open points: same `No access` behaviour for contacts as for files (see #3421). A contact UID is any vCard UID up to the column length, through `lib/Helper/UidHelper.php` shared with #3441 (e5663984e).

Backend:

- `lib/Controller/ApiColumnsController.php` (shared with #3420, #3421, #3441, #3467)
- `lib/Controller/ContactController.php`
- `lib/Db/Column.php` (shared with #3420, #3421, #3441)
- `lib/Helper/UidHelper.php` (shared with #3441; from a fix commit on integration)
- `lib/Service/ColumnTypes/TextContactBusiness.php`
- `lib/Service/ContactService.php`
- `lib/Service/RowObjectSerializer.php` (shared with #3441)

Frontend:

- `src/modules/detail/RowFiles.vue` (shared with #3421, #3436, #3448; from a fix commit on integration)
- `src/modules/detail/rowValues.js` (shared with #3421, #3436, #3448; from a fix commit on integration)
- `src/modules/main/partials/ColumnFormComponent.vue` (shared with #3420, #3421, #3441)
- `src/modules/main/partials/ColumnTypeSelection.vue` (shared with #3420, #3421, #3441)
- `src/modules/modals/CreateColumn.vue` (shared with #3420, #3421, #3441)
- `src/modules/modals/EditColumn.vue` (shared with #3420, #3421, #3441)
- `src/shared/components/ncTable/mixins/columnHandler.js` (shared with #3420, #3421, #3441)
- `src/shared/components/ncTable/mixins/columnParser.js` (shared with #3420, #3421, #3441)
- `src/shared/components/ncTable/mixins/columnsTypes/textContact.js`
- `src/shared/components/ncTable/partials/TableCell.js` (shared with #3420, #3421, #3441)
- `src/shared/components/ncTable/partials/TableCellContact.vue`
- `src/shared/components/ncTable/partials/columnTypePartials/forms/TextContactForm.vue`
- `src/shared/components/ncTable/partials/rowTypePartials/TextContactForm.vue`
- `src/shared/utils/contacts.js`

Tests:

- `cypress/component/utils/rowFields.cy.js` (shared with #3435; from a fix commit on integration)
- `playwright/e2e/cells-without-access.spec.ts` (shared with #3421; from a fix commit on integration)
- `playwright/e2e/column-contact.spec.ts`
- `tests/unit/Service/ColumnTypes/TextContactBusinessTest.php`
- `tests/unit/Service/ContactServiceTest.php`
- `tests/unit/Service/RowObjectInputConverterTest.php` (shared with #3441)
- `tests/unit/Service/RowObjectSerializerTest.php` (shared with #3441)
- `tests/unit/Service/RowRelationExtenderDatabaseTest.php` (shared with #3440, #3441)
- `tests/unit/Service/RowServiceObjectShapeTest.php` (shared with #3440, #3441)

Docs, data and screenshots:

- `screenshots/integration/` (3 files)
- `screenshots/proto-3442/` (4 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/RowOCSController.php`, `lib/ResponseDefinitions.php`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/RowOCSControllerTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| fa5f58eb5 | fix(contact-column): search matches the name and uid of a contact cell |
| a22a72fe6 | fix(columns): name the calendar and contact pickers by their column, and refuse a malformed UID as such |
| 7d14b7017 | fix(detail): a contact shows its name on a detail page, not its uid |
| 0e6f7d522 | test(cells): a reader sees No access for a file and a contact, and the builder is warned |
| c127e4d0f | feat(cells): a file or contact cell the reader may not see says No access |
| e5663984e | fix(columns): a contact column accepts any vCard UID up to the column length (new since fd7429c92) |
| 0f4542693 | test(columns): a contact column takes any vCard UID on a write, a row import and an application import (new since fd7429c92) |

Commits of the prototype branch dated 30 December (merged in the second round):

- 6c8cb286a style: new files use the legal comment copyright header
- fc52aa5ec fix(contact-column): search matches the name and uid of a contact cell
- 247088e16 fix(columns): name the calendar and contact pickers by their column, and refuse a malformed UID as such

Tests that cover it:

- Unit (PHP): TextContactBusinessTest, ContactServiceTest, RowObjectInputConverterTest, RowObjectSerializerTest, RowRelationExtenderDatabaseTest, RowServiceObjectShapeTest
- Frontend unit and component: rowFields.cy.js
- Playwright: cells-without-access.spec.ts, column-contact.spec.ts
- Newman: no journey folder exercises it

## #3439 Audit trail of row changes with a read endpoint

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3439-row-audit-trail`, fork PR #99
- Depends on: nothing. #3448 reads it. Conflicts with #3440 in `RowOCSController`, `ResponseDefinitions`, migrations and `info.xml`, already resolved on integration.
- Open points: none known.

Backend:

- `lib/AppInfo/Application.php` (shared with #3435, #3453)
- `lib/Db/RowAuditEntry.php`
- `lib/Db/RowAuditEntryMapper.php`
- `lib/Listener/RowAuditListener.php`
- `lib/Middleware/PermissionMiddleware.php` (shared with #3465, #3467)
- `lib/RowAudit/CellChanges.php`
- `lib/RowAudit/RowAuditScope.php`
- `lib/Service/ImportService.php`
- `lib/Service/RowAuditService.php`

Migrations:

- `lib/Migration/RemoveRowAuditEntriesWithoutTable.php`
- `lib/Migration/Version3000Date20261218100000.php` (shared with #3435)

Tests:

- `tests/unit/Listener/RowAuditListenerTest.php`
- `tests/unit/Middleware/PermissionMiddlewareTest.php` (shared with #3431, #3433, #3465, #3467)
- `tests/unit/Migration/RemoveRowAuditEntriesWithoutTableTest.php`
- `tests/unit/RowAudit/CellChangesTest.php`
- `tests/unit/Service/ImportServiceArrayTest.php`
- `tests/unit/Service/ImportServiceAuditLogTest.php`
- `tests/unit/Service/ImportServiceInlineStringTest.php`
- `tests/unit/Service/ImportServiceRowErrorsTest.php`
- `tests/unit/Service/ImportServiceUpsertRowTest.php`
- `tests/unit/Service/RowAuditServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3439/` (7 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/RowOCSController.php`, `lib/ResponseDefinitions.php`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/RowOCSControllerTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| d50339d05 | fix(audit): rows written by a manifest import start with a create entry |
| 4d9e9c813 | fix(audit): a delete entry holds the values the row had |
| 56b298d48 | chore(openapi): regenerate for the lock and audit changes |

Commits of the prototype branch dated 30 December (merged in the second round):

- 482bd7096 fix(api): refusals of OCS routes carry a message
- be399a464 fix(audit): a delete entry holds the values the row had
- 75100a823 fix(audit): keep the import constructor in the order of proto/base

Tests that cover it:

- Unit (PHP): RowAuditListenerTest, PermissionMiddlewareTest, RemoveRowAuditEntriesWithoutTableTest, CellChangesTest, ImportServiceArrayTest, ImportServiceAuditLogTest, ImportServiceInlineStringTest, ImportServiceRowErrorsTest, ImportServiceUpsertRowTest, RowAuditServiceTest
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3440 Advisory locks on rows

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3440-row-locks`, fork PR #110
- Depends on: nothing. #3448 and #3435 show the lock. See #3439 for the conflict.
- Open points: none known.

Backend:

- `lib/Controller/AOCSController.php`
- `lib/Controller/Api1Controller.php` (shared with #3421)
- `lib/Controller/Errors.php`
- `lib/Controller/PublicRowOCSController.php` (shared with #3438)
- `lib/Db/Row2Mapper.php` (shared with #3420, #3421)
- `lib/Db/RowLock.php`
- `lib/Db/RowLockMapper.php`
- `lib/Errors/RowLockedError.php`
- `lib/Service/RowLockService.php`
- `lib/Service/RowService.php` (shared with #3421, #3438)

Frontend:

- `src/modules/detail/DetailPageHeader.vue` (shared with #3435; from a fix commit on integration)

Migrations:

- `lib/Migration/Version3000Date20261219040000.php`

Tests:

- `tests/unit/Controller/Api1ControllerUpdateRowTest.php`
- `tests/unit/Service/RowLockServiceTest.php`
- `tests/unit/Service/RowRelationExtenderDatabaseTest.php` (shared with #3441, #3442)
- `tests/unit/Service/RowServiceFindInNodeTest.php`
- `tests/unit/Service/RowServiceFindPageTest.php`
- `tests/unit/Service/RowServiceFindReadableRowsTest.php`
- `tests/unit/Service/RowServiceObjectShapeTest.php` (shared with #3441, #3442)
- `tests/unit/Service/RowServiceRowNotFoundTest.php`
- `tests/unit/Service/RowServiceTagFilterTest.php`
- `tests/unit/Service/RowServiceUpdateSetTest.php`
- `tests/unit/Service/RowServiceUuidTest.php`
- `tests/unit/Service/RowServiceViewDefaultsTest.php`

Docs, data and screenshots:

- `screenshots/proto-3440/` (28 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/RowOCSController.php`, `lib/ResponseDefinitions.php`, `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/RowOCSControllerTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 56b298d48 | chore(openapi): regenerate for the lock and audit changes |
| fa0eec953 | fix(locks): a row lock holds on delete, on api/1 and through views |
| 46569fbe4 | fix(detail-page): a value changed in place locks the row, and the more menu is always a menu |

Commits of the prototype branch dated 30 December (merged in the second round):

- 34480f1cb fix(locks): a row lock holds on delete, on api/1 and through views
- 34a9cc269 chore(openapi): regenerate for the lock changes

Tests that cover it:

- Unit (PHP): Api1ControllerUpdateRowTest, RowLockServiceTest, RowRelationExtenderDatabaseTest, RowServiceFindInNodeTest, RowServiceFindPageTest, RowServiceFindReadableRowsTest, RowServiceObjectShapeTest, RowServiceRowNotFoundTest, RowServiceTagFilterTest, RowServiceUpdateSetTest, RowServiceUuidTest, RowServiceViewDefaultsTest
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3422 Load the data widget through the api/2 rows listing

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3422-data-widget-rows-listing`, fork PR #93
- Depends on: the rows listing on `proto/base`. #3429, #3430 and #3445 build on it (stacked branches). It brought the copies of `NcPagination`, `NcTable` and their helpers into `src/shared/components/ncVue/`, which #3430, #3432 and #3445 share.
- Open points: some filters stay on the client above paging (a list of values, magic values such as `@my-name`).

Frontend:

- `eslint.config.js` (shared with #3430, #3432, #3445)
- `src/modules/grid/widgets/DataWidget.vue` (shared with #3429, #3430, #3435, #3456, #3470)
- `src/shared/api/rowsListing.js` (shared with #3430, #3445, #3446)
- `src/shared/components/ncTable/NcTable.vue`
- `src/shared/components/ncTable/sections/CustomTable.vue` (shared with #3435, #3470)
- `src/shared/components/ncTable/sections/Options.vue` (shared with #3430; also changed by 351028e4b, see "Fixes where prototypes meet")
- `src/shared/components/ncTable/sections/PaginationBlock.vue` (also changed by dc00cb773, see "Fixes where prototypes meet")
- `src/shared/components/ncVue/NcPagination.vue` (shared with #3430, #3432, #3445)
- `src/shared/components/ncVue/createElementId.ts` (shared with #3430, #3432, #3445)
- `src/shared/components/ncVue/l10n.ts` (shared with #3430, #3432, #3445)

Tests:

- `cypress/component/DataWidget.cy.js` (shared with #3429, #3470)
- `cypress/component/GridWidget.cy.js` (shared with #3429, #3471, #3479)
- `playwright/e2e/context-grid-pages.spec.ts` (shared with #3425, #3429, #3479)

Docs, data and screenshots:

- `screenshots/proto-3422/` (7 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Service/GridWidgetTypes.php`, `src/modules/grid/GridWidget.vue`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge: none.

Tests that cover it:

- Unit (PHP): none of its own
- Frontend unit and component: DataWidget.cy.js, GridWidget.cy.js
- Playwright: context-grid-pages.spec.ts
- Newman: "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3429 One frontend store with a cache, on api/2

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3429-rows-store`, fork PR #128, and its two consumers `proto/3429-data-widget-on-store` and `proto/3429-table-view-on-store` (no fork PRs)
- Depends on: #3422 (data widget) and #3430 (table view) are the consumers; the consumer branches merge it with them.
- Open points: the refresh of every widget after a row change (30e792a8b) lives where the widgets of #3431, #3432, #3445 and #3446 meet the store, so it is on integration only; a cherry-pick onto the prototype branch conflicts in nine files.

Frontend:

- `src/modules/grid/widgets/DataWidget.vue` (shared with #3422, #3430, #3435, #3456, #3470)
- `src/modules/grid/widgets/rowChanges.js` (from a fix commit on integration)
- `src/store/data.js` (shared with #3430, #3435, #3448)

Tests:

- `cypress/component/DataWidget.cy.js` (shared with #3422, #3470)
- `cypress/component/GridWidget.cy.js` (shared with #3422, #3471, #3479)
- `cypress/component/store/rowCache.cy.js`
- `cypress/component/store/schemaCache.cy.js`
- `playwright/e2e/column-relation.spec.ts` (from a fix commit on integration)
- `playwright/e2e/context-grid-pages.spec.ts` (shared with #3422, #3425, #3479)
- `playwright/e2e/context-widget-requests.spec.ts` (from a fix commit on integration)
- `playwright/e2e/row-edit.spec.ts` (from a fix commit on integration)
- `playwright/e2e/tables-server-paging.spec.ts` (shared with #3430)

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 800c664c7 | fix(grid): a data widget shows a row created elsewhere on the page |
| 30e792a8b | fix(widgets): each widget reads once, and again after a row of its table changes |
| 97d85a3d9 | feat(store): the store reads columns and rows through api/2, each once |
| e1585c112 | test: the relation and row edit specs watch the api/2 reads the store now sends |

Tests that cover it:

- Unit (PHP): none of its own
- Frontend unit and component: DataWidget.cy.js, GridWidget.cy.js, rowCache.cy.js, schemaCache.cy.js
- Playwright: column-relation.spec.ts, context-grid-pages.spec.ts, context-widget-requests.spec.ts, row-edit.spec.ts, tables-server-paging.spec.ts
- Newman: "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3430 Server-side paging, filter and search in the table view above a row threshold

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3430-table-view-server-paging`, fork PR #148 (stacked on #3422)
- Depends on: #3422 (branch base, the `serverPaging` mode of the NcTable copy), #3424 for the default threshold.
- Open points: the browser click-through on PostgreSQL and the MariaDB write timing were not done. Open question: a page size setting for the table view.

Backend:

- `lib/Config/ConfigLexicon.php` (shared with #3446)
- `lib/Controller/PageController.php` (shared with #3446)
- `lib/Service/ConfigService.php`
- `lib/Settings/Admin.php` (shared with #3438)
- `templates/admin.php`

Frontend:

- `eslint.config.js` (shared with #3422, #3432, #3445)
- `package-lock.json` (shared with #3446)
- `package.json` (shared with #3446)
- `src/admin.js`
- `src/modules/admin/AdminSettings.vue`
- `src/modules/grid/widgets/DataWidget.vue` (shared with #3422, #3429, #3435, #3456, #3470)
- `src/modules/main/sections/MainWrapper.vue`
- `src/shared/api/rowsListing.js` (shared with #3422, #3445, #3446)
- `src/shared/components/ncTable/partials/TableHeaderColumnOptions.vue`
- `src/shared/components/ncTable/sections/Options.vue` (shared with #3422; also changed by 351028e4b, see "Fixes where prototypes meet")
- `src/shared/components/ncVue/NcPagination.vue` (shared with #3422, #3432, #3445)
- `src/shared/components/ncVue/createElementId.ts` (shared with #3422, #3432, #3445)
- `src/shared/components/ncVue/l10n.ts` (shared with #3422, #3432, #3445)
- `src/shared/utils/rowsPaging.js`
- `src/store/data.js` (shared with #3429, #3435, #3448)
- `vite.config.ts` (shared with #3438)

Tests:

- `cypress/component/utils/rowsListing.cy.js`
- `cypress/component/utils/rowsPaging.cy.js`
- `playwright/e2e/tables-admin-settings.spec.ts`
- `playwright/e2e/tables-server-paging.spec.ts` (shared with #3429)
- `tests/unit/Service/ConfigServiceRowsPagingThresholdTest.php`
- `tests/unit/Settings/AdminTest.php` (shared with #3438)

Docs, data and screenshots:

- `screenshots/proto-3430/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 1103463c5 | fix(paging): show the first row of a new page by scrolling back to the top |
| cef0a2ac2 | fix(paging): filter a selection column by the id of its option above the paging threshold |
| 88cd11e3d | fix(paging): leave out a selection filter whose label matches no option |
| a4d4b0e89 | feat(paging): offer the options of a selection column when filtering it by equality |
| 0a7310936 | test(paging): a spec that filters and scrolls on both sides of the paging threshold |
| 4f07810a0 | test(paging): find the search field by the name of its table |

Commits of the prototype branch dated 30 December (merged in the second round):

- 50666b650 fix(paging): show the first row of a new page by scrolling back to the top
- 33f6687b7 fix(paging): filter a selection column by the id of its option above the paging threshold
- cf1dfd3d8 fix(paging): leave out a selection filter whose label matches no option
- ed231285b feat(paging): offer the options of a selection column when filtering it by equality

Tests that cover it:

- Unit (PHP): ConfigServiceRowsPagingThresholdTest, AdminTest
- Frontend unit and component: rowsListing.cy.js, rowsPaging.cy.js
- Playwright: tables-admin-settings.spec.ts, tables-server-paging.spec.ts
- Newman: "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3424 Benchmark the rows API on a table of 100k rows

- Reviewer side: docs
- Prototype branch: `proto/3424-rows-benchmark`, fork PR #131
- Depends on: nothing; #3430 takes its threshold from it.
- Open points: not measured on MariaDB (see the benchmark README).

Tests:

- `tests/benchmark/README.md`
- `tests/benchmark/rows-api.py`

Docs, data and screenshots:

- `screenshots/proto-3424/` (1 files)

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 8a5cd958b | docs(benchmark): the aggregate route groups, the paging threshold, and what is still unmeasured on MariaDB |

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3470 Frontend utilities on the Tables data adapter: schema shapes, display names, fields, visibility and the edit state

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3470-data-adapter-utilities`, fork PR #149, and `proto/3470-save-schema` (no fork PR, stacked on it)
- Depends on: #3467: `proto/3470-save-schema` merged `proto/3467-column-update-delete` for `saveSchema`.
- Open points: none known.

Backend:

- `lib/Controller/ContextController.php` (shared with #3443, #3465)

Frontend:

- `src/modules/grid/widgets/DataWidget.vue` (shared with #3422, #3429, #3430, #3435, #3456)
- `src/modules/modals/AddWidget.vue` (shared with #3428, #3435, #3453, #3473, #3479)
- `src/shared/adapter/schemaApi.js`
- `src/shared/adapter/tablesSchema.js`
- `src/shared/adapter/useManifestEditor.js`
- `src/shared/adapter/useWidgetForm.js`
- `src/shared/adapter/visibleWhen.js`
- `src/shared/components/ncTable/sections/CustomTable.vue` (shared with #3422, #3435)

Tests:

- `cypress/component/AddWidget.cy.js` (shared with #3479)
- `cypress/component/DataWidget.cy.js` (shared with #3422, #3429)
- `cypress/component/SchemaFormField.cy.js`
- `cypress/component/adapter/noOpenRegister.cy.js`
- `cypress/component/adapter/schemaApi.cy.js`
- `cypress/component/adapter/tablesSchema.cy.js`
- `cypress/component/adapter/useManifestEditor.cy.js`
- `cypress/component/adapter/useWidgetForm.cy.js`
- `cypress/component/adapter/visibleWhen.cy.js`
- `playwright/e2e/context-data-widget-title.spec.ts`
- `tests/integration/features/bootstrap/FeatureContext.php`
- `tests/unit/Controller/ContextControllerNodeInputTest.php` (shared with #3465)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| dfbe6e43e | fix(adapter): a relation property in getSchema refers to its target table or view |
| c17c62518 | fix(adapter): the manifest editor reads pages keyed by id and saves what changed |
| 27709c3d6 | fix(adapter): saveSchema sends removals last and says which changes were saved |

Commits of the prototype branch dated 30 December (merged in the second round):

- 9d7d91de0 fix(applications): the create route answers the application as the read does
- 787fcb3fe fix(adapter): a relation property in getSchema refers to its target table or view
- 7749b3fcb fix(adapter): the manifest editor reads pages keyed by id and saves what changed
- 58215b426 fix(applications): the create route answers the application as the read does
- 670caa8b1 fix(adapter): a relation property in getSchema refers to its target table or view
- 82f984d31 fix(adapter): the manifest editor reads pages keyed by id and saves what changed
- d24892fb3 fix(adapter): saveSchema sends removals last and says which changes were saved

Tests that cover it:

- Unit (PHP): ContextControllerNodeInputTest
- Frontend unit and component: AddWidget.cy.js, DataWidget.cy.js, SchemaFormField.cy.js, noOpenRegister.cy.js, schemaApi.cy.js, tablesSchema.cy.js, useManifestEditor.cy.js, useWidgetForm.cy.js, visibleWhen.cy.js
- Playwright: context-data-widget-title.spec.ts
- Newman: no journey folder exercises it

## #3479 Add and style a widget, with the shared widget form helpers

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3479-widget-form-helpers`, fork PR #140
- Depends on: nothing on its own. The widget issues (#3425 to #3433, #3445 to #3447, #3473) change the same widget files (`GridWidget.vue`, `SchemaForm.vue`, `GridWidgetTypes.php`), so it goes first among them (inferred). Shares `Widget.php`, `WidgetInput.php` and `WidgetService.php` with #3427 and #3453.
- Open points: none known. The column guard over every setting that names a field was added on integration after the merge.

Backend:

- `lib/Db/Widget.php` (shared with #3427, #3431, #3453, #3473)
- `lib/Model/WidgetInput.php` (shared with #3427)
- `lib/Model/WidgetStyle.php`
- `lib/Service/WidgetColumnGuard.php`
- `lib/Service/WidgetService.php` (shared with #3427, #3453, #3465)
- `lib/Service/WidgetSourceService.php`

Frontend:

- `src/modules/grid/GridPage.vue` (shared with #3428, #3433, #3435, #3453, #3471)
- `src/modules/grid/TextTableEditor.vue`
- `src/modules/grid/WidgetFilterEditor.vue`
- `src/modules/grid/widgets/TextWidget.vue` (shared with #3471)
- `src/modules/modals/AddWidget.vue` (shared with #3428, #3435, #3453, #3470, #3473)
- `src/modules/modals/RemoveWidgetFile.vue`

Migrations:

- `lib/Migration/Version3000Date20261228030000.php`

Tests:

- `cypress/component/AddWidget.cy.js` (shared with #3470)
- `cypress/component/GridWidget.cy.js` (shared with #3422, #3429, #3471)
- `cypress/component/RemoveWidgetFile.cy.js`
- `cypress/component/TextTableEditor.cy.js`
- `cypress/component/gridLayout.cy.js`
- `playwright/e2e/context-grid-pages.spec.ts` (shared with #3422, #3425, #3429)
- `playwright/e2e/context-widget-dialog-checks.spec.ts` (from a fix commit on integration)
- `tests/unit/Db/WidgetTest.php`
- `tests/unit/Model/WidgetStyleTest.php`
- `tests/unit/Service/WidgetColumnGuardTest.php`
- `tests/unit/Service/WidgetServiceColumnGuardTest.php`
- `tests/unit/Service/WidgetServiceStyleTest.php`
- `tests/unit/Service/WidgetServiceTest.php` (shared with #3465)
- `tests/unit/Service/WidgetSourceServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3479/` (4 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/ContextPageController.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/gridLayout.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/MenuServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| bd283d004 | fix(widgets): a setting that names a field is checked against the source |
| ea6aa9c29 | fix(grid-pages): a widget settings error names the widget by its position and title |
| fa837d0f7 | feat(text-widget): the text widget shows Markdown (inferred) |
| 1aed99531 | feat(widgets): settings required by another setting say so in the schema |
| 5bac420e1 | fix(widget-dialog): the dialog refuses a widget the server would refuse |
| 7af28a038 | fix(widgets): the widget dialog picks columns from the source and closes on Escape |
| c933b8237 | test(grid-pages): the widget dialog refuses what the server refuses, and a builder keeps the work on a page |
| 2e50f9444 | test(applications): the widget dialog spec reads the nodes of the create answer keyed by id |

Commits of the prototype branch dated 30 December (merged in the second round):

- e066464d2 feat(text-widget): the text widget shows Markdown
- 853f1868c fix(widget-dialog): the dialog refuses a widget the server would refuse

Tests that cover it:

- Unit (PHP): WidgetTest, WidgetStyleTest, WidgetColumnGuardTest, WidgetServiceColumnGuardTest, WidgetServiceStyleTest, WidgetServiceTest, WidgetSourceServiceTest
- Frontend unit and component: AddWidget.cy.js, GridWidget.cy.js, RemoveWidgetFile.cy.js, TextTableEditor.cy.js, gridLayout.cy.js
- Playwright: context-grid-pages.spec.ts, context-widget-dialog-checks.spec.ts
- Newman: "3 Builder designs pages and widgets" (inferred from tests/COVERAGE.md)

## #3425 Label, divider and banner widgets

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3425-divider-widget`, fork PR #95
- Depends on: #3479 for the widget dialog (inferred from the shared widget files).
- Open points: none known.

Frontend:

- `src/modules/grid/widgets/BannerWidget.vue`
- `src/modules/grid/widgets/DividerWidget.vue`
- `src/modules/grid/widgets/LabelWidget.vue`

Tests:

- `playwright/e2e/context-grid-pages.spec.ts` (shared with #3422, #3429, #3479)

Docs, data and screenshots:

- `screenshots/proto-3425/` (2 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge: none.

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: context-grid-pages.spec.ts
- Newman: no journey folder exercises it

## #3426 Image and video widgets

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3426-image-video-widgets`, fork PR #109
- Depends on: #3479 for the widget dialog (inferred from the shared widget files).
- Open points: question from the prototype: what an import does with a file id from another instance.

Backend:

- `lib/Service/WidgetFileTypes.php`

Frontend:

- `src/modules/grid/FileField.vue`
- `src/modules/grid/widgets/ImageWidget.vue`
- `src/modules/grid/widgets/VideoWidget.vue`

Tests:

- `playwright/e2e/context-image-widget.spec.ts`
- `playwright/e2e/context-video-widget.spec.ts`
- `playwright/fixtures/clip-test-1.mp4`
- `tests/unit/Service/WidgetFileTypesTest.php`

Docs, data and screenshots:

- `screenshots/proto-3426/` (9 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/ContextPageController.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge: none.

Commits of the prototype branch dated 30 December (merged in the second round):

- f4a6dde2f fix(pages): an image widget refuses a file that is no image

Tests that cover it:

- Unit (PHP): WidgetFileTypesTest
- Playwright: context-image-widget.spec.ts, context-video-widget.spec.ts
- Newman: no journey folder exercises it

## #3427 Link, links, quicklinks, tile and menu widgets

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3427-link-widgets`, fork PR #125
- Depends on: #3479 (shared widget files; fix ebb1d8a75 is where the two meet). #3444 is stacked on this branch.
- Open points: none known. Fork PR #163 (`proto/3427-manifest-links`) is now on the branch: links travel in the manifest by technical name (10383a541, here); its column setting commit is under #3473 and its groups commit under #3444.

Backend:

- `lib/Db/Widget.php` (shared with #3431, #3453, #3473, #3479)
- `lib/Model/WidgetInput.php` (shared with #3479)
- `lib/Service/ManifestImportService.php` (shared with #3444, #3451, #3452, #3473)
- `lib/Service/ManifestService.php` (shared with #3444, #3450, #3451, #3452, #3473)
- `lib/Service/WidgetService.php` (shared with #3453, #3465, #3479)

Frontend:

- `src/modules/grid/LinkEditor.vue`
- `src/modules/grid/LinkItemsEditor.vue`
- `src/modules/grid/linkTarget.js`
- `src/modules/grid/widgets/LinkWidget.vue`
- `src/modules/grid/widgets/LinksWidget.vue`
- `src/modules/grid/widgets/MenuWidget.vue`
- `src/modules/grid/widgets/QuickLinksWidget.vue`
- `src/modules/grid/widgets/TileWidget.vue`

Migrations:

- `lib/Migration/EmptyLinksOutsideTheirApplication.php`

Tests:

- `playwright/e2e/context-link-widgets.spec.ts`
- `tests/unit/Migration/EmptyLinksOutsideTheirApplicationTest.php`
- `tests/unit/Service/ManifestImportServiceTest.php` (shared with #3444, #3451, #3452, #3473)
- `tests/unit/Service/ManifestServiceTest.php` (shared with #3444, #3450, #3452, #3473)
- `tests/unit/Service/WidgetServiceLinksTest.php`

Docs, data and screenshots:

- `screenshots/proto-3427/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `lib/Service/PageService.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 943085336 | test: the links repair test gives its applications and nodes the slugs they need (inferred) |
| ebb1d8a75 | fix(pages): a widget keeps its theme colours when its links are checked |

Commits of the prototype branch dated 30 December (merged in the second round):

- 8c8871cd4 style: new files use the legal comment copyright header
- 7553c92bf fix(pages): a link whose target is gone is kept as broken, so the page still saves

Prototype branch commits that reached the branch after fd7429c92:

- 10383a541 fix(manifest): links travel by technical name and may name a later page (from `proto/3427-manifest-links`)
- 25eff315b style(manifest): docblock alignment and import order as php-cs-fixer wants (from `proto/3427-manifest-links`)

Tests that cover it:

- Unit (PHP): EmptyLinksOutsideTheirApplicationTest, ManifestImportServiceTest, ManifestServiceTest, WidgetServiceLinksTest
- Playwright: context-link-widgets.spec.ts
- Newman: no journey folder exercises it

## #3428 Container widget

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3428-container-widget`, fork PR #130
- Depends on: #3479 for the widget dialog (inferred); the tabs widget parent link on `proto/base`.
- Open points: none known.

Frontend:

- `src/modules/grid/GridCanvas.vue` (shared with #3471)
- `src/modules/grid/GridLevel.vue` (shared with #3471)
- `src/modules/grid/GridPage.vue` (shared with #3433, #3435, #3453, #3471, #3479)
- `src/modules/grid/widgets/ContainerWidget.vue`
- `src/modules/modals/AddWidget.vue` (shared with #3435, #3453, #3470, #3473, #3479)

Tests:

- `playwright/e2e/context-container-widget.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3428/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/widgetRegistry.js`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge: none.

Commits of the prototype branch dated 30 December (merged in the second round):

- f56e41ab6 fix(pages): the container's own border setting is called Frame

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: context-container-widget.spec.ts
- Newman: no journey folder exercises it

## #3431 Stat, delta, gauge and stats block widgets

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3431-stat-widgets`, fork PR #97
- Depends on: #3479 for the widget dialog and settings form (inferred from the shared widget files). The prototype carries its own `AggregateService` (`api/2/.../aggregate`) next to the `AggregationService` that `proto/base` has; integration keeps both. #3432 and #3433 build on it.
- Open points: the number check of the aggregate (6ccd9bcae) and the `NcStatsBlock` copy (5597b4d27) conflict on the prototype branch and live on integration only. The switch of widget filters to filter groups (7a6557501, with the repair step `ConvertWidgetFiltersToGroups`) is a decision taken on 30 December and is not on any prototype branch. Open question: REST or GraphQL for the aggregate.

Backend:

- `lib/Db/Widget.php` (shared with #3427, #3453, #3473, #3479)
- `lib/Model/RowListQuery.php` (shared with #3432, #3433; from a fix commit on integration)
- `lib/Service/AggregateService.php` (shared with #3432)
- `lib/Service/AggregationService.php` (shared with #3432; inferred)
- `lib/Service/WidgetFilterConverter.php` (shared with #3432; from a fix commit on integration)

Frontend:

- `src/modules/grid/ListEditor.vue`
- `src/modules/grid/widgets/StatWidget.vue` (shared with #3433)
- `src/modules/grid/widgets/aggregate.js` (shared with #3432, #3433)
- `src/modules/grid/widgets/statFormat.js`
- `src/shared/components/ncVue/NcStatsBlock.vue` (from a fix commit on integration)

Migrations:

- `lib/Migration/ConvertWidgetFiltersToGroups.php` (shared with #3432; from a fix commit on integration)

Tests:

- `playwright/e2e/context-stat-widgets.spec.ts`
- `tests/frontend/statFormat.test.mjs`
- `tests/unit/Middleware/PermissionMiddlewareTest.php` (shared with #3433, #3439, #3465, #3467)
- `tests/unit/Migration/ConvertWidgetFiltersToGroupsTest.php` (shared with #3432; from a fix commit on integration)
- `tests/unit/Model/RowListQueryTest.php` (shared with #3432, #3433; from a fix commit on integration)
- `tests/unit/Service/AggregateServiceTest.php` (shared with #3432)
- `tests/unit/Service/WidgetFilterConverterTest.php` (shared with #3432; from a fix commit on integration)

Docs, data and screenshots:

- `screenshots/proto-3431/` (2 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/RowOCSController.php`, `lib/ResponseDefinitions.php`, `lib/Service/GridWidgetTypes.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Controller/RowOCSControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 24c912579 | fix(widgets): a stat over a number column reads with its prefix, suffix and decimals |
| 6ccd9bcae | fix(aggregate): a sum, average, lowest or highest needs a number column |
| 5597b4d27 | feat(widgets): the stats block uses a copy of NcStatsBlock |
| 7a6557501 | feat(widgets): stat and chart widgets filter with groups of conditions, as views do |
| 9bf97ecde | fix(widgets): psalm reads a widget filter setting as the filter groups the types checked (inferred) |

Commits of the prototype branch dated 30 December (merged in the second round):

- 0e55f61eb refactor(widgets): the stat widget aggregate reads through AggregationService
- 90fb19e05 style: new files use the legal comment copyright header
- 846845320 chore(openapi): regenerate openapi-full.json, which lacked the aggregate route
- a01a607ef fix(widgets): a stat over a number column reads with its prefix, suffix and decimals
- 48052e03f test(widgets): the aggregate controller test expects the format key

Tests that cover it:

- Unit (PHP): PermissionMiddlewareTest, ConvertWidgetFiltersToGroupsTest, RowListQueryTest, AggregateServiceTest, WidgetFilterConverterTest
- Frontend unit and component: statFormat.test.mjs
- Playwright: context-stat-widgets.spec.ts
- Newman: "3 Builder designs pages and widgets", "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3432 Chart and stacked bar widgets

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3432-chart-widgets`, fork PR #100 (stacked on #3431; merged together with #3433)
- Depends on: #3431 (aggregate route and settings), the NcTable copy from #3422 and #3445.
- Open points: a palette with checked contrast for more than five groups. Open question: chart component in Tables or in nextcloud-vue. The line and pie commits (967922d3c, bd15ab3e0) exist on integration only.

Backend:

- `lib/Model/RowListQuery.php` (shared with #3431, #3433; from a fix commit on integration)
- `lib/Service/AggregateService.php` (shared with #3431)
- `lib/Service/AggregationService.php` (shared with #3431; inferred)
- `lib/Service/RowQueryResolver.php` (shared with #3420, #3421)
- `lib/Service/WidgetFilterConverter.php` (shared with #3431; from a fix commit on integration)

Frontend:

- `eslint.config.js` (shared with #3422, #3430, #3445)
- `src/modules/grid/widgets/ChartWidget.vue` (shared with #3433)
- `src/modules/grid/widgets/aggregate.js` (shared with #3431, #3433)
- `src/shared/components/ncVue/NcCard.vue` (shared with #3445)
- `src/shared/components/ncVue/NcPagination.vue` (shared with #3422, #3430, #3445)
- `src/shared/components/ncVue/NcTable.vue` (shared with #3445)
- `src/shared/components/ncVue/createElementId.ts` (shared with #3422, #3430, #3445)
- `src/shared/components/ncVue/l10n.ts` (shared with #3422, #3430, #3445)

Migrations:

- `lib/Migration/ConvertWidgetFiltersToGroups.php` (shared with #3431; from a fix commit on integration)

Tests:

- `playwright/e2e/context-chart-widgets.spec.ts`
- `tests/unit/Migration/ConvertWidgetFiltersToGroupsTest.php` (shared with #3431; from a fix commit on integration)
- `tests/unit/Model/RowListQueryTest.php` (shared with #3431, #3433; from a fix commit on integration)
- `tests/unit/Service/AggregateServiceTest.php` (shared with #3431)
- `tests/unit/Service/WidgetFilterConverterTest.php` (shared with #3431; from a fix commit on integration)

Docs, data and screenshots:

- `screenshots/proto-3432/` (5 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/RowOCSController.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Controller/RowOCSControllerTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 967922d3c | feat(grid): the table of values of a chart uses NcTable |
| bd15ab3e0 | feat(grid): chart widget draws line and pie charts as plain SVG |
| d77822d2a | docs(screenshots): line and pie charts at 1280 and 360 px |
| 2cb51c262 | test(e2e): line and pie chart widgets draw SVG |
| a9b8ab7dc | fix(widgets): a chart grouped or stacked by a relation names the related rows |
| 96cc35f0e | fix(widgets): the parts of a chart use the theme's colours for graphics |
| d1cfd6c3b | test(e2e): drop the chart tests a merge declared twice |
| 7a6557501 | feat(widgets): stat and chart widgets filter with groups of conditions, as views do |
| 9bf97ecde | fix(widgets): psalm reads a widget filter setting as the filter groups the types checked (inferred) |

Tests that cover it:

- Unit (PHP): ConvertWidgetFiltersToGroupsTest, RowListQueryTest, AggregateServiceTest, WidgetFilterConverterTest
- Playwright: context-chart-widgets.spec.ts
- Newman: "3 Builder designs pages and widgets", "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3433 Page filter widget for the widgets on a page

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3433-page-filter`, fork PR #101 (stacked on #3432)
- Depends on: #3431 and #3432 (the widgets that follow it), #3422 for list widgets.
- Open points: none known.

Backend:

- `lib/Model/RowListQuery.php` (shared with #3431, #3432; from a fix commit on integration)
- `lib/Service/PageFilterService.php`

Frontend:

- `src/modules/grid/GridPage.vue` (shared with #3428, #3435, #3453, #3471, #3479)
- `src/modules/grid/widgets/ChartWidget.vue` (shared with #3432)
- `src/modules/grid/widgets/PageFilterFields.vue`
- `src/modules/grid/widgets/PageFilterWidget.vue`
- `src/modules/grid/widgets/StatWidget.vue` (shared with #3431)
- `src/modules/grid/widgets/aggregate.js` (shared with #3431, #3432)
- `src/modules/modals/PageFilterDialog.vue`

Tests:

- `playwright/e2e/context-page-filter.spec.ts`
- `tests/unit/Middleware/PermissionMiddlewareTest.php` (shared with #3431, #3439, #3465, #3467)
- `tests/unit/Model/RowListQueryTest.php` (shared with #3431, #3432; from a fix commit on integration)
- `tests/unit/Service/PageFilterServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3433/` (5 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/ContextPageController.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `lib/Service/PageService.php`, `openapi.json`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 6449261fd | fix(page-filter): the page filter adds to a widget's own filter and is checked |
| 7a03d91fc | feat(page-filter): the fields sit in a row, and on a narrow screen open in a dialog |
| 1891b87c4 | style(e2e): the page filter spec uses the legal comment header |

Commits of the prototype branch dated 30 December (merged in the second round):

- 8c0978bff feat(page-filter): the fields sit in a row, and on a narrow screen open in a dialog

Tests that cover it:

- Unit (PHP): PermissionMiddlewareTest, RowListQueryTest, PageFilterServiceTest
- Playwright: context-page-filter.spec.ts
- Newman: no journey folder exercises it

## #3445 Object table and card grid widgets

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3445-object-table-card-grid`, fork PR #119 (stacked on #3422)
- Depends on: #3422 (branch base), #3435 for opening a row in its detail page (fix 3ab5c05d6, integration only), #3421 for the file preview on a card.
- Open points: none known. The read-only row dialog for readers is on the branch and on integration.

Frontend:

- `eslint.config.js` (shared with #3422, #3430, #3432)
- `src/modules/grid/widgets/CardGridWidget.vue`
- `src/modules/grid/widgets/ObjectTableWidget.vue`
- `src/modules/grid/widgets/listWidget.js` (shared with #3446, #3447)
- `src/modules/grid/widgets/titleColumn.js` (from a fix commit on integration)
- `src/modules/modals/EditRow.vue` (shared with #3448)
- `src/shared/api/rowsListing.js` (shared with #3422, #3430, #3446)
- `src/shared/components/ncVue/NcCard.vue` (shared with #3432)
- `src/shared/components/ncVue/NcPagination.vue` (shared with #3422, #3430, #3432)
- `src/shared/components/ncVue/NcTable.vue` (shared with #3432)
- `src/shared/components/ncVue/createElementId.ts` (shared with #3422, #3430, #3432)
- `src/shared/components/ncVue/l10n.ts` (shared with #3422, #3430, #3432)

Tests:

- `cypress/component/utils/cardOf.cy.js` (shared with #3421; from a fix commit on integration)
- `playwright/e2e/context-object-table.spec.ts`
- `playwright/e2e/detail-page-files-and-readers.spec.ts` (shared with #3436; from a fix commit on integration)
- `tests/frontend/titleColumn.test.mjs` (from a fix commit on integration)

Docs, data and screenshots:

- `screenshots/proto-3445/` (7 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Service/GridWidgetTypes.php`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/widgetRegistry.js`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 5c926d309 | feat(grid): a card shows the preview of the file in a file column |
| b549a11f8 | fix(grid): a card or list without a title field is named by a text column, not the status |
| 3ab5c05d6 | fix(grid): a row of an object table, card grid or map opens in its detail page |
| e975bcce2 | fix(rows): a user who may only read a row sees its values, not a form |
| 21405a4fb | test(e2e): the Files tab, readable activity and the read-only row for a reader |
| 598539693 | refactor(rows): the read-only row lists its values without the grid module |
| d40bd4fda | fix(grid): a list widget loads its table before it opens a row in the dialog (inferred) |
| 19e80ed66 | fix(widgets): a card shows the photo of a file column from the rows listing |

Commits of the prototype branch dated 30 December (merged in the second round):

- c9423f9b6 style: new files use the legal comment copyright header
- 654f5266d fix(rows): a user who may only read a row sees its values, not a form
- b486d7528 refactor(rows): the read-only row lists its values without the grid module

Tests that cover it:

- Unit (PHP): none of its own
- Frontend unit and component: cardOf.cy.js, titleColumn.test.mjs
- Playwright: context-object-table.spec.ts, detail-page-files-and-readers.spec.ts
- Newman: "3 Builder designs pages and widgets" (inferred from tests/COVERAGE.md)

## #3446 Map widget

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3446-map-widget`, fork PR #120 (stacked on #3445)
- Depends on: #3445 (branch base), #3420 for the geojson part (merged into the branch).
- Open points: an admin setting for the tile address (occ only today).

Backend:

- `lib/Config/ConfigLexicon.php` (shared with #3430)
- `lib/Controller/PageController.php` (shared with #3430)
- `lib/Service/MapTileService.php`

Frontend:

- `package-lock.json` (shared with #3430)
- `package.json` (shared with #3430)
- `src/modules/grid/widgets/MapWidget.vue`
- `src/modules/grid/widgets/listWidget.js` (shared with #3445, #3447)
- `src/shared/api/rowsListing.js` (shared with #3422, #3430, #3445)

Tests:

- `playwright/e2e/context-map-widget.spec.ts`
- `tests/unit/Service/MapTileServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3446/` (6 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `lib/Service/GridWidgetTypes.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 3ab5c05d6 | fix(grid): a row of an object table, card grid or map opens in its detail page |

Commits of the prototype branch dated 30 December (merged in the second round):

- 0179af66d chore(openapi): regenerate the full spec with the JSON column route
- 6023e8734 feat(map-widget): the columns a map needs say so in the widget schema

Tests that cover it:

- Unit (PHP): MapTileServiceTest
- Playwright: context-map-widget.spec.ts
- Newman: "3 Builder designs pages and widgets" (inferred from tests/COVERAGE.md)

## #3447 Related rows widget

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3447-related-rows`, fork PR #121 (stacked on #3446)
- Depends on: #3446 (branch base), #3435 for the detail page link.
- Open points: on a view source, `out` does not check that a target row is in the view.

Frontend:

- `src/modules/grid/widgets/RelatedRowsWidget.vue`
- `src/modules/grid/widgets/listWidget.js` (shared with #3445, #3446)

Tests:

- `playwright/e2e/context-related-rows.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3447/` (11 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/RowOCSController.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Controller/RowOCSControllerTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 5f0473501 | fix(related-rows): a related row links to the detail page of its own table |

Commits of the prototype branch dated 30 December (merged in the second round):

- 531268be6 refactor(rows): write related rows through the ordinary row update
- e826866b9 fix(related-rows): a related row links to the detail page of its own table

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: context-related-rows.spec.ts
- Newman: "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3473 Timeline, week strip and stages widgets for rows with dates and a status

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3473-stages`, fork PR #154. The week strip (#156) and timeline (#159) branches are not on integration.
- Depends on: #3435 for the step list on a row page (from the prototype note). The column setting of the widget form came with this branch.
- Open points: the week strip and the timeline parts of the issue are not on the branch. The column setting travels in the manifest by technical name (83fe7a456, from fork PR #163).

Backend:

- `lib/Db/Widget.php` (shared with #3427, #3431, #3453, #3479)
- `lib/Service/ManifestImportService.php` (shared with #3427, #3444, #3451, #3452)
- `lib/Service/ManifestService.php` (shared with #3427, #3444, #3450, #3451, #3452)

Frontend:

- `src/modules/grid/stages.js`
- `src/modules/grid/widgets/StagesWidget.vue`
- `src/modules/modals/AddWidget.vue` (shared with #3428, #3435, #3453, #3470, #3479)

Tests:

- `tests/frontend/stages.test.mjs`
- `tests/unit/Service/ContextServiceSlugTest.php`
- `tests/unit/Service/ManifestImportServiceTest.php` (shared with #3427, #3444, #3451, #3452)
- `tests/unit/Service/ManifestServiceTest.php` (shared with #3427, #3444, #3450, #3452)

Docs, data and screenshots:

- `screenshots/proto-3473/` (4 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `lib/Service/PageService.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/gridLayout.js`, `src/modules/grid/widgetRegistry.js`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge: none.

Commits of the prototype branch dated 30 December (merged in the second round):

- 07c35db50 fix(pages): a stages widget takes only a selection column of its source
- b1dd6343f fix(manifest): the stage column travels by its technical name
- d74c4f1f5 feat(pages): move a row by its stage on the page of that row
- ea86aef66 chore(pages): regenerate openapi-full.json and fix the import order

Prototype branch commits that reached the branch after fd7429c92:

- 83fe7a456 fix(manifest): a column setting travels by the technical name of its column (from `proto/3427-manifest-links`)
- 25eff315b style(manifest): docblock alignment and import order as php-cs-fixer wants (from `proto/3427-manifest-links`)

Tests that cover it:

- Unit (PHP): ContextServiceSlugTest, ManifestImportServiceTest, ManifestServiceTest
- Frontend unit and component: stages.test.mjs
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3443 Settings and user preferences of an application

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3443-application-settings`, fork PR #102
- Depends on: nothing. #3449 and #3471 are stacked on it; #3450 exports its values. Its classes were renamed after applications on integration (#3465).
- Open points: none known.

Backend:

- `lib/Controller/ApplicationPreferencesController.php` (shared with #3465; from a fix commit on integration)
- `lib/Controller/ApplicationSettingsController.php` (shared with #3465; from a fix commit on integration)
- `lib/Controller/ContextController.php` (shared with #3465, #3470)
- `lib/Db/ApplicationSetting.php` (shared with #3465; from a fix commit on integration)
- `lib/Db/ApplicationSettingMapper.php` (shared with #3465; from a fix commit on integration)
- `lib/Model/ContextScheme.php`
- `lib/Service/ApplicationPreferencesService.php` (shared with #3465; from a fix commit on integration)
- `lib/Service/ApplicationSettingsService.php` (shared with #3465; from a fix commit on integration)
- `lib/UserMigration/TablesMigrator.php` (shared with #3455, #3465)

Migrations:

- `lib/Migration/Version3000Date20261218110000.php`

Tests:

- `tests/unit/Controller/ApplicationPreferencesControllerTest.php` (shared with #3465; from a fix commit on integration)
- `tests/unit/Controller/ApplicationSettingsControllerTest.php` (shared with #3465; from a fix commit on integration)
- `tests/unit/Service/ApplicationPreferencesServiceTest.php` (shared with #3465; from a fix commit on integration)
- `tests/unit/Service/ApplicationSettingsServiceTest.php` (shared with #3465; from a fix commit on integration)
- `tests/unit/TablesMigratorTest.php` (shared with #3465)

Docs, data and screenshots:

- `screenshots/proto-3443/` (1 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/MenuServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 61b22c612 | refactor(settings): name the settings classes after applications |
| e4c02b38f | refactor(preferences): name the preferences classes after applications |

Commits of the prototype branch dated 30 December (merged in the second round):

- 888839298 docs(screenshots): requests and responses for application settings and preferences
- 436851226 fix(settings): empty settings and preferences are JSON objects
- f2d961b33 fix(settings): a schema change must fit the stored values

Tests that cover it:

- Unit (PHP): ApplicationPreferencesControllerTest, ApplicationSettingsControllerTest, ApplicationPreferencesServiceTest, ApplicationSettingsServiceTest, TablesMigratorTest
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3449 Settings page type of an application

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3449-settings-page`, fork PR #113 (stacked on #3443)
- Depends on: #3443 (branch base), #3444 for the group limit of the page.
- Open points: none known.

Frontend:

- `src/modules/grid/ContextPageBar.vue` (shared with #3453)
- `src/modules/settings/SettingsPage.vue`

Tests:

- `playwright/e2e/context-settings-page.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3449/` (5 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/Service/PageService.php`, `openapi-full.json`, `openapi.json`, `src/modules/grid/gridLayout.js`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 9025432ac | fix(settings): keep the other values on save, enforce minimum and maximum, show list settings |
| 8eeab90ea | test(settings): a number out of range is refused, lists show, saving one setting keeps the others |

Commits of the prototype branch dated 30 December (merged in the second round):

- bc73c64ff fix(settings): keep the other values on save, enforce minimum and maximum, show list settings
- 513b68dcb test(settings): a number out of range is refused, lists show, saving one setting keeps the others
- a7040259d chore(openapi): regenerate openapi-full.json after the merge of proto/base

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: context-settings-page.spec.ts
- Newman: no journey folder exercises it

## #3471 Grid pages on the dashboard page component, with a per-user layout and the full header and text widgets

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3471-grid-pages`, fork PR #158 (stacked on #3443)
- Depends on: #3443 (branch base): a user's own layout lives in the application preferences under `pageLayouts`. The header and text widget additions change the widget files of #3479.
- Open points: the prototype note says `proto/base` was never merged into this branch (conflicts in six files, among them `ContextScheme` and `ContextService`); the merge into integration resolved them (inferred: the files merged cleanly enough to build and test).

Frontend:

- `src/modules/grid/GridCanvas.vue` (shared with #3428)
- `src/modules/grid/GridLevel.vue` (shared with #3428)
- `src/modules/grid/GridPage.vue` (shared with #3428, #3433, #3435, #3453, #3479)
- `src/modules/grid/userLayout.js`
- `src/modules/grid/widgets/HeaderWidget.vue`
- `src/modules/grid/widgets/TextWidget.vue` (shared with #3479)

Tests:

- `cypress/component/GridCanvas.cy.js`
- `cypress/component/GridPage.cy.js`
- `cypress/component/GridWidget.cy.js` (shared with #3422, #3429, #3479)
- `cypress/component/HeaderWidget.cy.js`
- `cypress/component/SchemaForm.cy.js`
- `cypress/component/TextWidget.cy.js`
- `cypress/component/userLayout.cy.js`
- `playwright/e2e/context-grid-user-layout.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3471/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `lib/Service/GridWidgetTypes.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/SchemaForm.vue`, `src/modules/grid/gridLayout.js`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge: none.

Prototype branch commits that reached the branch after fd7429c92:

- e70c774f1 feat(grid): a user's own layout of a grid page merges over the builder's (from `proto/3471-grid-pages`)
- 167d89abb feat(grid): a grid page shows the user's own layout with a reset (from `proto/3471-grid-pages`)
- 969188dc0 feat(grid): a user hides a widget from their own view of a page (from `proto/3471-grid-pages`)
- a67b99ef3 feat(grid): a user moves and resizes widgets in their own view by keyboard (from `proto/3471-grid-pages`)
- e6453e91f test(grid): the text widget never runs markup from its text (from `proto/3471-grid-pages`)
- 1d426ab05 feat(grid): the header widget has one call-to-action button (from `proto/3471-grid-pages`)
- 66983e344 fix(grid-pages): a widget settings error names the widget by its position and title (from `proto/3471-grid-pages`)
- f4d9cf092 feat(grid): the text widget renders Markdown when its format says so (from `proto/3471-grid-pages`)
- 459d3d992 feat(grid): a user drags and resizes widgets of a page in their own view (from `proto/3471-grid-pages`)
- 3d5c12c25 feat(grid): the header widget takes a background image from Files (from `proto/3471-grid-pages`)
- f29d9e289 fix(grid): read the user's page layouts from the preferences in the answer (from `proto/3471-grid-pages`)
- 2f9e6c40a test(grid): a user drags a widget, keeps it after a reload and resets it (from `proto/3471-grid-pages`)
- f6bf6d12f docs(grid): screenshots of the header image and the Markdown text widget (from `proto/3471-grid-pages`)
- dd7ceb4b0 feat(grid): the Markdown of the text widget renders small tables (from `proto/3471-grid-pages`)

Tests that cover it:

- Unit (PHP): none of its own
- Frontend unit and component: GridCanvas.cy.js, GridPage.cy.js, GridWidget.cy.js, HeaderWidget.cy.js, SchemaForm.cy.js, TextWidget.cy.js, userLayout.cy.js
- Playwright: context-grid-user-layout.spec.ts
- Newman: no journey folder exercises it

## #3444 Limit menu items, pages and widgets to groups

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3444-group-visibility`, fork PR #111 (stacked on #3427)
- Depends on: #3427 (branch base). #3453 is stacked on it.
- Open points: the scheme import dialog does not show missing groups. Groups in the manifest (1a3159193) came with fork PR #163.

Backend:

- `lib/Manifest/application-manifest.v1.schema.json` (shared with #3450, #3452, #3458)
- `lib/Service/ManifestImportService.php` (shared with #3427, #3451, #3452, #3473)
- `lib/Service/ManifestService.php` (shared with #3427, #3450, #3451, #3452, #3473)
- `lib/Service/MenuService.php` (shared with #3453, #3465)

Frontend:

- `src/modules/modals/MenuItemGroups.vue` (shared with #3453; from a fix commit on integration)

Tests:

- `tests/unit/Service/ManifestImportServiceTest.php` (shared with #3427, #3451, #3452, #3473)
- `tests/unit/Service/ManifestServiceTest.php` (shared with #3427, #3450, #3452, #3473)
- `tests/unit/Service/PageServiceGroupsTest.php` (shared with #3453)

Docs, data and screenshots:

- `screenshots/proto-3444/` (1 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/Db/PageMapper.php`, `lib/Service/PageService.php`, `openapi-full.json`, `tests/unit/Service/MenuServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 47ab6a0f6 | test(pages): PageServiceGroupsTest builds PageService with its merged dependencies (inferred) |
| 826376dfd | feat(visibility): mark limited pages in the page bar and limit menu items in a dialog |

Commits of the prototype branch dated 30 December (merged in the second round):

- 6bd0f6c63 docs(screenshots): requests and responses for group visibility
- e99bf10d2 test(menu): a manager's menu item carries its groups
- 0d357dd82 chore(openapi): regenerate openapi-full.json for the group and link routes
- d9fb1af65 fix(pages): a member gets no link to a page limited to other groups

Prototype branch commits that reached the branch after fd7429c92:

- 1a3159193 fix(manifest): groups of pages and menu items travel with the application (from `proto/3427-manifest-links`)
- 25eff315b style(manifest): docblock alignment and import order as php-cs-fixer wants (from `proto/3427-manifest-links`)

Tests that cover it:

- Unit (PHP): ManifestImportServiceTest, ManifestServiceTest, PageServiceGroupsTest
- Playwright: none of its own
- Newman: "3 Builder designs pages and widgets", "6 Reader reads and is refused every change" (inferred from tests/COVERAGE.md)

## #3453 Editor for visibility rules on menu items, pages and widgets

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3453-visibility-editor`, fork PR #116 (stacked on #3444)
- Depends on: #3444 (branch base).
- Open points: none known.

Backend:

- `lib/AppInfo/Application.php` (shared with #3435, #3439)
- `lib/Controller/MenuController.php` (shared with #3466)
- `lib/Db/MenuItem.php`
- `lib/Db/MenuItemMapper.php` (shared with #3465)
- `lib/Db/Widget.php` (shared with #3427, #3431, #3473, #3479)
- `lib/Db/WidgetMapper.php` (shared with #3465)
- `lib/Helper/GroupVisibility.php`
- `lib/Listener/GroupVisibilityCleanupListener.php`
- `lib/Service/MenuService.php` (shared with #3444, #3465)
- `lib/Service/PermissionsService.php` (shared with #3465)
- `lib/Service/WidgetService.php` (shared with #3427, #3465, #3479)

Frontend:

- `src/modules/grid/ContextPageBar.vue` (shared with #3449)
- `src/modules/grid/GridPage.vue` (shared with #3428, #3433, #3435, #3471, #3479)
- `src/modules/modals/AddWidget.vue` (shared with #3428, #3435, #3470, #3473, #3479)
- `src/modules/modals/ContextPageForm.vue` (shared with #3435, #3437, #3456)
- `src/modules/modals/MenuItemGroups.vue` (shared with #3444; from a fix commit on integration)
- `src/shared/components/ncGroupsField/GroupsField.vue`
- `src/shared/components/ncGroupsField/LimitedMarker.vue`
- `src/store/store.js` (shared with #3435, #3437, #3456, #3466)

Migrations:

- `lib/Migration/RemoveDeletedGroupsFromVisibility.php`
- `lib/Migration/Version3000Date20261219000000.php`
- `lib/Migration/Version3000Date20261219010000.php`
- `lib/Migration/Version3000Date20261219020000.php`

Tests:

- `playwright/e2e/visibility-editor.spec.ts`
- `playwright/e2e/visibility.spec.ts`
- `tests/unit/Controller/MenuControllerTest.php`
- `tests/unit/Helper/GroupVisibilityTest.php`
- `tests/unit/Service/MenuServiceGroupsTest.php`
- `tests/unit/Service/MenuServiceLockTest.php` (shared with #3465)
- `tests/unit/Service/MenuServiceWritesTest.php` (shared with #3465)
- `tests/unit/Service/PageServiceGroupsTest.php` (shared with #3444)

Docs, data and screenshots:

- `screenshots/proto-3453/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/PageService.php`, `openapi.json`, `src/modules/grid/GridWidget.vue`, `src/modules/grid/gridLayout.js`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 826376dfd | feat(visibility): mark limited pages in the page bar and limit menu items in a dialog |
| 411e66947 | test(visibility-editor): press Escape only while the group list is open |

Commits of the prototype branch dated 30 December (merged in the second round):

- c5d2dc35f feat(visibility): mark limited pages in the page bar

Tests that cover it:

- Unit (PHP): MenuControllerTest, GroupVisibilityTest, MenuServiceGroupsTest, MenuServiceLockTest, MenuServiceWritesTest, PageServiceGroupsTest
- Playwright: visibility-editor.spec.ts, visibility.spec.ts
- Newman: no journey folder exercises it

## #3434 Design of the detail page and form page of an application

- Reviewer side: docs (design note, both reviewers)
- Prototype branch: `proto/3434-detail-form-design`, fork PR #96
- Depends on: nothing. #3435, #3436 and #3437 follow it.
- Open points: the Linked tab waits for #3468, which is not on integration.

Docs, data and screenshots:

- `REUSE.toml` (shared with #3438)
- `docs/design/detail-and-form-pages.md`
- `docs/design/mockups/confirm.html`
- `docs/design/mockups/detail.html`
- `docs/design/mockups/form.html`
- `docs/design/mockups/mock.css`
- `screenshots/proto-3434/` (6 files)

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| a55c28a1c | docs(design): the row address keeps the page id, and the build follows the note |

Commits of the prototype branch dated 30 December (merged in the second round):

- d9e254314 docs(design): the row address keeps the page id, and the build follows the note

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3435 Detail page type for one row

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3435-detail-page`, fork PR #98
- Depends on: #3434 (design). #3436, #3437, #3447 and #3448 build on it (stacked branches); `nodeRelId` on the page response is used by #3436 and #3447.
- Open points: the Linked tab waits for #3468. The header and the in-place edit of the design note (59b7762c1, 46569fbe4) were built on integration only.

Backend:

- `lib/AppInfo/Application.php` (shared with #3439, #3453)
- `lib/Db/ContextMapper.php` (shared with #3455, #3465)
- `lib/Reference/RowReferenceProvider.php`

Frontend:

- `src/modules/detail/DetailPageHeader.vue` (shared with #3440; from a fix commit on integration)
- `src/modules/grid/GridPage.vue` (shared with #3428, #3433, #3453, #3471, #3479)
- `src/modules/grid/widgets/DataWidget.vue` (shared with #3422, #3429, #3430, #3456, #3470)
- `src/modules/grid/widgets/RowWidget.vue`
- `src/modules/modals/AddWidget.vue` (shared with #3428, #3453, #3470, #3473, #3479)
- `src/modules/modals/ContextPageForm.vue` (shared with #3437, #3453, #3456)
- `src/shared/components/ncTable/partials/TableRow.vue`
- `src/shared/components/ncTable/sections/CustomTable.vue` (shared with #3422, #3470)
- `src/store/data.js` (shared with #3429, #3430, #3448)
- `src/store/store.js` (shared with #3437, #3453, #3456, #3466)
- `src/views/LinkReferenceWidget.vue`

Migrations:

- `lib/Migration/Version3000Date20261218100000.php` (shared with #3439)

Tests:

- `cypress/component/ContextPageBar.cy.js` (inferred)
- `cypress/component/utils/rowFields.cy.js` (shared with #3442; from a fix commit on integration)
- `playwright/e2e/context-detail-page.spec.ts`
- `tests/unit/Db/ContextMapperTest.php` (shared with #3465)
- `tests/unit/Db/PageTest.php` (shared with #3437, #3455, #3456, #3465)
- `tests/unit/Reference/RowReferenceProviderTest.php`

Docs, data and screenshots:

- `screenshots/integration/` (3 files)
- `screenshots/proto-3435/` (6 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `lib/Service/PageService.php`, `openapi.json`, `src/modules/grid/gridLayout.js`, `src/modules/grid/widgetRegistry.js`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/GridWidgetTypesTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 2c58996c7 | fix(grid): a detail page has no tab in the page bar until a row has opened it (inferred) |
| 3dcd2cf59 | test(detail-page): close the Edit row dialog once it holds the focus (inferred) |
| 6414c1249 | fix(detail-page): a data widget on the detail page of its table shows the fields of the row |
| 3008f38b3 | fix(detail-page): read a row address from the table of its page only |
| ce7acfbb9 | fix(detail-page): the metadata widget shows every value at its default height |
| 7d14b7017 | fix(detail): a contact shows its name on a detail page, not its uid |
| 59b7762c1 | feat(detail-page): the header of the design note, and fields that change in place |
| 46569fbe4 | fix(detail-page): a value changed in place locks the row, and the more menu is always a menu |

Commits of the prototype branch dated 30 December (merged in the second round):

- b47f38db7 fix(contexts): no null array offset when a page without a table is exported
- baacec860 fix(detail-page): a data widget on the detail page of its table shows the fields of the row
- 6a828355f fix(detail-page): read a row address from the table of its page only

Tests that cover it:

- Unit (PHP): ContextMapperTest, PageTest, RowReferenceProviderTest
- Frontend unit and component: ContextPageBar.cy.js, rowFields.cy.js
- Playwright: context-detail-page.spec.ts
- Newman: "5 User adds, edits, links and deletes rows" (inferred from tests/COVERAGE.md)

## #3448 Show the audit trail and the lock on the detail page

- Reviewer side: frontend (Remko)
- Prototype branch: `proto/3448-detail-audit-lock`, fork PR #115 (stacked on #3435)
- Depends on: #3435 (branch base), #3439 and #3440.
- Open points: none known.

Frontend:

- `src/App.vue` (shared with #3476)
- `src/modules/detail/DetailRowLock.vue`
- `src/modules/detail/DetailRowSidebar.vue` (shared with #3436, #3455)
- `src/modules/detail/RowActivity.vue`
- `src/modules/detail/RowFiles.vue` (shared with #3421, #3436, #3442; from a fix commit on integration)
- `src/modules/detail/rowValues.js` (shared with #3421, #3436, #3442; from a fix commit on integration)
- `src/modules/modals/EditRow.vue` (shared with #3445)
- `src/modules/modals/Modals.vue` (shared with #3458)
- `src/store/data.js` (shared with #3429, #3430, #3435)

Tests:

- `playwright/e2e/detail-page-audit-lock.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3448/` (7 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `src/pages/Context.vue`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| e900f8143 | feat(detail): a Files tab in the detail sidebar, and readable values in Activity |
| 9ddd4a52e | fix(detail): open the activity on its tab, name related rows in it, keep the row title at 360 px |

Commits of the prototype branch dated 30 December (merged in the second round):

- 52c3901ff fix(detail): name related rows in the activity and keep the row title at 360 px

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: detail-page-audit-lock.spec.ts
- Newman: no journey folder exercises it

## #3436 Sidebar of the detail page with files, relations and activity

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3436-detail-sidebar`, fork PR #126 (stacked on #3448; reached integration inside #3455)
- Depends on: #3448 (branch base), #3439, #3435, #3421 for the Files tab. The Files tab exists twice: e900f8143 on integration, and a88ba1622 with 080d27329 from `proto/3423-path-5` (inferred from their subjects). #3455 and #3456 are stacked on it.
- Open points: the Linked tab waits for #3468. Incoming relations from a column that targets a view of the row's table are not matched.

Backend:

- `lib/Controller/RowRelationsController.php`
- `lib/Db/ColumnMapper.php` (shared with #3467)
- `lib/Service/RowRelationsService.php`

Frontend:

- `src/modules/detail/DetailRowSidebar.vue` (shared with #3448, #3455)
- `src/modules/detail/RowFiles.vue` (shared with #3421, #3442, #3448; from a fix commit on integration)
- `src/modules/detail/RowRelations.vue`
- `src/modules/detail/rowValues.js` (shared with #3421, #3442, #3448; from a fix commit on integration)

Tests:

- `playwright/e2e/detail-page-files-and-readers.spec.ts` (shared with #3445; from a fix commit on integration)
- `playwright/e2e/detail-page-sidebar-relations.spec.ts`
- `tests/unit/Service/RowRelationsServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3436/` (2 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `lib/ResponseDefinitions.php`, `openapi.json`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| e900f8143 | feat(detail): a Files tab in the detail sidebar, and readable values in Activity |
| 21405a4fb | test(e2e): the Files tab, readable activity and the read-only row for a reader |
| 9ddd4a52e | fix(detail): open the activity on its tab, name related rows in it, keep the row title at 360 px |

Prototype branch commits that reached the branch after fd7429c92:

- a88ba1622 feat(detail): a files tab in the sidebar of a detail page (from `proto/3423-path-5`) (inferred)
- 080d27329 fix(detail): the files tab reads the cells of the row the page shows (from `proto/3423-path-5`) (inferred)

Tests that cover it:

- Unit (PHP): RowRelationsServiceTest
- Playwright: detail-page-files-and-readers.spec.ts, detail-page-sidebar-relations.spec.ts
- Newman: no journey folder exercises it

## #3455 Configure the sidebar of a detail page

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3455-sidebar-editor`, fork PR #137 (stacked on #3436)
- Depends on: #3436 (branch base).
- Open points: none known.

Backend:

- `lib/Db/ContextMapper.php` (shared with #3435, #3465)
- `lib/Helper/PageSidebar.php`
- `lib/Service/ColumnService.php` (shared with #3420, #3437, #3441, #3456, #3467)
- `lib/Service/PageSidebarService.php`
- `lib/UserMigration/TablesMigrator.php` (shared with #3443, #3465)

Frontend:

- `src/modules/detail/DetailRowSidebar.vue` (shared with #3436, #3448)
- `src/modules/detail/DetailSidebarEditor.vue`

Migrations:

- `lib/Migration/RemoveDeletedColumnsFromPageSidebars.php`
- `lib/Migration/Version3000Date20261227170000.php`

Tests:

- `playwright/e2e/detail-page-sidebar-editor.spec.ts`
- `tests/unit/Db/PageTest.php` (shared with #3435, #3437, #3456, #3465)
- `tests/unit/Helper/PageSidebarTest.php`
- `tests/unit/Migration/RemoveDeletedColumnsFromPageSidebarsTest.php`
- `tests/unit/Service/ColumnServiceAuditLogTest.php` (shared with #3437, #3456, #3467)
- `tests/unit/Service/PageSidebarServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3455/` (4 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `openapi.json`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 8db600d90 | fix(detail): the sidebar editor offers only the tabs a detail page has, and Escape closes it |

Commits of the prototype branch dated 30 December (merged in the second round):

- 80b24e6a7 test(page): a grid page serializes its default sidebar
- 8adcb2330 fix(detail): the sidebar editor offers only the tabs a detail page has, and Escape closes it

Tests that cover it:

- Unit (PHP): PageTest, PageSidebarTest, RemoveDeletedColumnsFromPageSidebarsTest, ColumnServiceAuditLogTest, PageSidebarServiceTest
- Playwright: detail-page-sidebar-editor.spec.ts
- Newman: no journey folder exercises it

## #3456 Configure the list of a table or view page

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3456-page-list`, fork PR #155 (stacked on #3436)
- Depends on: #3436 (branch base). The list dialog reads the view settings of the table view (`src/shared/utils/viewSetting.js`).
- Open points: at 360 px the pager row of the data widget is wider than the screen (also on grid pages; the prototype note leaves it out of this issue). The merge fallout in the OpenAPI output and tests was fixed on the branch (689a4db64).

Backend:

- `lib/Helper/PageListSettings.php`
- `lib/Service/ColumnService.php` (shared with #3420, #3437, #3441, #3455, #3467)
- `lib/Service/PageListService.php`

Frontend:

- `src/modules/grid/ListPage.vue`
- `src/modules/grid/widgets/DataWidget.vue` (shared with #3422, #3429, #3430, #3435, #3470)
- `src/modules/modals/ContextPageForm.vue` (shared with #3435, #3437, #3453)
- `src/modules/modals/ListSettingsDialog.vue`
- `src/shared/utils/viewSetting.js`
- `src/store/store.js` (shared with #3435, #3437, #3453, #3466)

Migrations:

- `lib/Migration/RepairListPageSettings.php`
- `lib/Migration/Version3000Date20261227210000.php`

Tests:

- `playwright/e2e/context-list-page.spec.ts`
- `tests/unit/Db/PageTest.php` (shared with #3435, #3437, #3455, #3465)
- `tests/unit/Helper/PageListSettingsTest.php`
- `tests/unit/Migration/RepairListPageSettingsTest.php`
- `tests/unit/Service/ColumnServiceAuditLogTest.php` (shared with #3437, #3455, #3467)
- `tests/unit/Service/ColumnServiceFormatTest.php` (from a fix commit on integration)
- `tests/unit/Service/ColumnServiceMultiRelationTest.php` (from a fix commit on integration)
- `tests/unit/Service/PageListServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3456/` (11 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/ResponseDefinitions.php`, `lib/Service/ContextService.php`, `lib/Service/PageService.php`, `openapi.json`, `src/modules/grid/gridLayout.js`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Controller/ContextPageControllerTest.php`, `tests/unit/Service/ContextPagesRoundTripTest.php`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 689a4db64 | fix(merge): finish the openapi and test fallout of the list page merge (new since fd7429c92) |

Prototype branch commits that reached the branch after fd7429c92:

- b46b95823 feat(pages): the list settings of a table or view page (from `proto/3456-page-list`)
- 1ed62baa6 feat(pages): store the list settings on the page (from `proto/3456-page-list`)
- cba504485 feat(pages): a list page bound to one table or view (from `proto/3456-page-list`)
- 74ab7016c feat(pages): add a list page through the API (from `proto/3456-page-list`)
- def325119 feat(pages): a list page is read, changed and deleted like the other pages (from `proto/3456-page-list`)
- 7b4e12531 docs(openapi): the list page route and the page's list settings (from `proto/3456-page-list`)
- c299a4ace docs(openapi): the list settings route of a list page (from `proto/3456-page-list`)
- b0eb6fc58 feat(pages): save the list settings of a list page (from `proto/3456-page-list`)
- 06a614325 feat(pages): bind a list page to another table or view (from `proto/3456-page-list`)
- bc85e18c9 feat(pages): a deleted column leaves the list pages that name it (from `proto/3456-page-list`)
- b7ce4b603 feat(pages): list pages come along in export and import (from `proto/3456-page-list`)
- 2d93f6ed5 test(pages): list pages survive a scheme round trip and a column cleanup query (from `proto/3456-page-list`)
- 1bb17841c feat(pages): add a list page from the page form (from `proto/3456-page-list`)
- f714bf77f feat(pages): list pages show in the page bar, with an end-to-end spec (from `proto/3456-page-list`)
- b0dff35eb feat(pages): a list page shows the rows of its table or view (from `proto/3456-page-list`)
- caf3fae35 feat(pages): configure the list of a list page in a dialog (from `proto/3456-page-list`)
- 215a70d08 feat(pages): a list page sorts its rows by its own sort (from `proto/3456-page-list`)
- 8d76ba717 feat(pages): a list page shows only the columns it lists (from `proto/3456-page-list`)
- 22827870a feat(pages): a list page draws its quick filters above the rows (from `proto/3456-page-list`)
- 029da6b21 feat(pages): the list dialog keeps and edits up to three sort rules (from `proto/3456-page-list`)
- 28f7e2915 feat(pages): a repair step trims stored list settings to the shown columns (from `proto/3456-page-list`)

Tests that cover it:

- Unit (PHP): PageTest, PageListSettingsTest, RepairListPageSettingsTest, ColumnServiceAuditLogTest, ColumnServiceFormatTest, ColumnServiceMultiRelationTest, PageListServiceTest
- Playwright: context-list-page.spec.ts
- Newman: no journey folder exercises it

## #3437 Form page type to create a row

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3437-form-page`, fork PR #129 (stacked on #3435; reached integration inside #3438)
- Branch state: five later commits on the branch are cherry-picks of the integration fixes below, so the branch and integration agree on them.
- Depends on: #3435 (branch base). #3438 is stacked on it. Storing column defaults on the server (4bc66144a) is shared with #3438.
- Open points: none known.

Backend:

- `lib/Model/FormConfig.php`
- `lib/Service/ColumnService.php` (shared with #3420, #3441, #3455, #3456, #3467)

Frontend:

- `src/modules/form/FormPage.vue` (shared with #3438)
- `src/modules/form/FormStepsEditor.vue` (shared with #3438)
- `src/modules/modals/ContextPageForm.vue` (shared with #3435, #3453, #3456)
- `src/store/store.js` (shared with #3435, #3453, #3456, #3466)

Migrations:

- `lib/Migration/Version3000Date20261224100000.php` (shared with #3421)

Tests:

- `playwright/e2e/context-form-page.spec.ts`
- `playwright/e2e/row-defaults.spec.ts` (shared with #3438; from a fix commit on integration)
- `tests/unit/Db/PageTest.php` (shared with #3435, #3455, #3456, #3465)
- `tests/unit/Model/FormConfigTest.php`
- `tests/unit/Service/ColumnServiceAuditLogTest.php` (shared with #3455, #3456, #3467)

Docs, data and screenshots:

- `screenshots/proto-3437/` (6 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/Db/PageMapper.php`, `lib/ResponseDefinitions.php`, `lib/Service/PageService.php`, `openapi.json`, `src/modules/grid/gridLayout.js`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| b4cb5f81e | fix(form-page): store the defaults of the columns a form does not ask for |
| dcad63027 | fix(form-page): open a created row on the detail page of its table |
| 237b17d87 | fix(form-page): check the range of a number, and tell a reader the form cannot be sent |
| 4bc66144a | feat(rows): the server stores the default of every column a new row leaves out |
| b36027ba6 | test(rows): the server stores the default of a column a new row or a public form leaves out |
| eab0248ab | feat(form-page): steps in NcStepper, an error summary, and Open or Create another |

Tests that cover it:

- Unit (PHP): PageTest, FormConfigTest, ColumnServiceAuditLogTest
- Playwright: context-form-page.spec.ts, row-defaults.spec.ts
- Newman: "5 User adds, edits, links and deletes rows", "6 Reader reads and is refused every change" (inferred from tests/COVERAGE.md)

## #3438 Submit a form page without an account

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3438-public-form`, fork PR #141 (stacked on #3437; merged twice, the second time on 30 December)
- Depends on: #3437 (branch base).
- Open points: API change made on integration: every row create stores the default of a column the request leaves out (`lib/Service/ColumnDefaults.php`).

Backend:

- `lib/Capabilities.php` (shared with #3421, #3466)
- `lib/Controller/ApiPublicColumnsController.php`
- `lib/Controller/FormPageShareController.php`
- `lib/Controller/PublicFormOCSController.php`
- `lib/Controller/PublicFormSettingsController.php`
- `lib/Controller/PublicRowOCSController.php` (shared with #3440)
- `lib/Controller/PublicSharePageController.php`
- `lib/Db/ShareMapper.php`
- `lib/Service/ColumnDefaults.php`
- `lib/Service/PublicFormService.php`
- `lib/Service/RowService.php` (shared with #3421, #3440)
- `lib/Service/ShareService.php` (shared with #3465)
- `lib/Settings/Admin.php` (shared with #3430)
- `lib/Settings/SharingAdmin.php` (added in a merge commit)
- `openapi-administration.json`
- `templates/settings-admin.php` (shared with #3476)

Frontend:

- `src/modules/form/FormPage.vue` (shared with #3437)
- `src/modules/form/FormShareLink.vue`
- `src/modules/form/FormStepsEditor.vue` (shared with #3437)
- `src/pages/PublicTableView.vue`
- `src/settings-admin.js`
- `src/views/AdminSettings.vue`
- `vite.config.ts` (shared with #3430)

Migrations:

- `lib/Migration/DeleteLinkSharesOfDeletedPages.php`

Tests:

- `playwright/e2e/public-form.spec.ts`
- `playwright/e2e/row-defaults.spec.ts` (shared with #3437; from a fix commit on integration)
- `tests/unit/CapabilitiesTest.php` (shared with #3466)
- `tests/unit/Controller/ApiPublicColumnsControllerTest.php`
- `tests/unit/Controller/FormPageShareControllerTest.php`
- `tests/unit/Controller/PublicFormSettingsControllerTest.php`
- `tests/unit/Controller/PublicRowOCSControllerPageShareTest.php`
- `tests/unit/Controller/PublicSharePageControllerTest.php`
- `tests/unit/Migration/DeleteLinkSharesOfDeletedPagesTest.php`
- `tests/unit/Service/ColumnDefaultsTest.php`
- `tests/unit/Service/PublicFormServiceTest.php`
- `tests/unit/Service/ShareServiceTest.php` (shared with #3465)
- `tests/unit/Settings/AdminTest.php` (shared with #3430)
- `tests/unit/Settings/SharingAdminTest.php` (added in a merge commit)

Docs, data and screenshots:

- `REUSE.toml` (shared with #3434)
- `screenshots/proto-3438/` (3 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/RowOCSController.php`, `lib/Service/ContextService.php`, `lib/Service/PageService.php`, `openapi-full.json`, `openapi.json`, `src/pages/Context.vue`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/MenuServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 6d6e3ada4 | test(public-form): run the spec serially |
| 4bc66144a | feat(rows): the server stores the default of every column a new row leaves out |
| b36027ba6 | test(rows): the server stores the default of a column a new row or a public form leaves out |
| 1978dfcc3 | test(public-form): with public forms off the share part warns and offers no link |

Commits of the prototype branch dated 30 December (merged in the second round):

- 74d84d81a docs(screenshots): the public form at 1280 and 360 px
- 7095f951c fix(forms): numbers, rate limits and unknown tokens on the public form
- d45b5e625 fix(forms): the share part says when public forms are off
- 66b46f79e chore(openapi): the administration spec carries the publicForms capability
- 5ec26a67b feat(forms): administrators turn public forms on or off in the settings
- ad0c7619f style(forms): lint fixes for the settings entry and the number check
- 2181d7a1e feat(rows): the server stores the default of every column a new row leaves out

Prototype branch commits that reached the branch after fd7429c92:

- f62e05b15 fix(settings): the public forms switch in the admin settings has its styles (from `proto/3438-public-form`)

Tests that cover it:

- Unit (PHP): CapabilitiesTest, ApiPublicColumnsControllerTest, FormPageShareControllerTest, PublicFormSettingsControllerTest, PublicRowOCSControllerPageShareTest, PublicSharePageControllerTest, DeleteLinkSharesOfDeletedPagesTest, ColumnDefaultsTest, PublicFormServiceTest, ShareServiceTest, AdminTest, SharingAdminTest
- Playwright: public-form.spec.ts, row-defaults.spec.ts
- Newman: no journey folder exercises it

## #3476 Application shell and navigation from the component library

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3476-application-shell`, fork PR #157 (stacked on #3466)
- Depends on: #3466 (branch base), the menu of the applications on `proto/base`. #3475 (roadmap page type) was built on this branch.
- Open points: the missing-app and setup phases read `requiredApps` and `setupSteps`, which no API returns yet (#3459). Every table or view menu item shows a counter until the menu item gets an opt-in field. "Edit application" opens the existing dialog until the designer (#3480) exists. The admin section for missing apps came with this branch.

Backend:

- `lib/Settings/IntegrationAppsSection.php`
- `templates/settings-admin.php` (shared with #3438)
- `templates/settings-integration-apps.php` (added in a merge commit)

Frontend:

- `src/App.vue` (shared with #3448)
- `src/modules/application/ApplicationNavigation.vue`
- `src/modules/application/ApplicationPageRenderer.vue` (shared with #3475)
- `src/modules/application/ApplicationShell.vue`
- `src/modules/application/applicationShell.js`

Tests:

- `cypress/component/ApplicationNavigation.cy.js`
- `cypress/component/ApplicationPageRenderer.cy.js`
- `cypress/component/applicationShell.cy.js`
- `playwright/e2e/application-shell.spec.ts`
- `tests/unit/Settings/IntegrationAppsSectionTest.php`

Docs, data and screenshots:

- `screenshots/proto-3476/` (11 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `src/pages/Context.vue`

Fix commits on integration after the merge: none.

Prototype branch commits that reached the branch after fd7429c92:

- bc2748c80 feat(applications): an application opens in its own shell with its menu (from `proto/3476-application-shell`)
- b6de949b2 feat(applications): the start page is Home in the application menu (from `proto/3476-application-shell`)
- 09b214e35 feat(applications): pages render through a page renderer by page type (from `proto/3476-application-shell`)
- 4edcfd64f fix(applications): the edit entry opens the editor without leaving the page (from `proto/3476-application-shell`)
- a625204ce feat(settings): admins see which apps Tables applications can use are missing (from `proto/3476-application-shell`)
- 44be2671f test(applications): the reader of the shell spec is made in its own context (from `proto/3476-application-shell`)
- 9d56c48ce feat(applications): menu items show how many rows their table or view has (from `proto/3476-application-shell`)
- a8be07341 test(applications): the shell spec and screenshots prove the row counter (from `proto/3476-application-shell`)
- c7ea3d2e2 docs(applications): the counter screenshots are rows of the README table (from `proto/3476-application-shell`)

Tests that cover it:

- Unit (PHP): IntegrationAppsSectionTest
- Frontend unit and component: ApplicationNavigation.cy.js, ApplicationPageRenderer.cy.js, applicationShell.cy.js
- Playwright: application-shell.spec.ts
- Newman: no journey folder exercises it

## #3475 More page types: link cards, files, map and wiki, and later reports, search and roadmap

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: no `proto/3475-*` branch is on the snapshot. The roadmap page type was built on `proto/3476-application-shell` (fork PR #157, whose description names "the roadmap page type of #3475"). `proto/3475-more-page-types` (#106) and `proto/3475-files-page` (#122) are not on the branch.
- Depends on: #3476 (the branch it was built on), the page `settings` column it adds.
- Open points: only the features and roadmap page type is on the branch. Link cards, files, map and wiki page types are not.

Backend:

- `lib/Db/ApplicationMapper.php` (shared with #3465)
- `lib/Model/RoadmapSettings.php`
- `lib/Service/ApplicationService.php` (shared with #3465)

Frontend:

- `src/modules/application/ApplicationPageRenderer.vue` (shared with #3476)
- `src/modules/application/FeaturesRoadmapPage.vue`
- `src/modules/application/featuresRoadmap.js`

Migrations:

- `lib/Migration/Version3000Date20261230000000.php`

Tests:

- `cypress/component/FeaturesRoadmapPage.cy.js`
- `playwright/e2e/roadmap-page.spec.ts`
- `tests/unit/Db/PageSettingsTest.php`
- `tests/unit/Model/RoadmapSettingsTest.php`

Docs, data and screenshots:

- `screenshots/proto-3476/` (5 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `lib/Controller/ContextPageController.php`, `lib/Db/Page.php`, `lib/ResponseDefinitions.php`, `lib/Service/PageService.php`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Service/ContextServiceTest.php`, `tests/unit/Service/PageServiceTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 180408c7d | test(pages): a page answers its roadmap settings, null on a grid page (new since fd7429c92) |

Prototype branch commits that reached the branch after fd7429c92:

- 5efe7fb6b feat(applications): a features and roadmap page lists entries and shows one in the sidebar (from `proto/3476-application-shell`)
- 24903c99b feat(applications): a features and roadmap page type stores its entries in the page settings (from `proto/3476-application-shell`)
- eedcafdd6 chore(openapi): regenerate the spec for the roadmap page routes and page settings (from `proto/3476-application-shell`)
- 2ffbcd619 feat(applications): roadmap pages keep their entries through export and import (from `proto/3476-application-shell`)
- 41080d7d8 feat(applications): an editor saves the entries of a roadmap page (from `proto/3476-application-shell`)
- 22d4f1800 test(applications): a Playwright walk and screenshots prove the roadmap page (from `proto/3476-application-shell`)
- e0143796f fix(applications): the roadmap sidebar opens beside the page, not below it (from `proto/3476-application-shell`)

Tests that cover it:

- Unit (PHP): PageSettingsTest, RoadmapSettingsTest
- Frontend unit and component: FeaturesRoadmapPage.cy.js
- Playwright: roadmap-page.spec.ts
- Newman: no journey folder exercises it

## #3450 Export an application as a manifest on api/2

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3450-manifest-export`, fork PR #103
- Depends on: the stored slugs on `proto/base`, #3443 for settings. #3451 is stacked on it.
- Open points: fork PR #163 (see #3427) added links, column settings and groups to the manifest; those commits are under #3427, #3444 and #3473. Of the manifest fixes on `proto/3423-path-3`, three are on the branch (7e7fce9f0, 916aee69e here, and the path 3 spec under #3423); four are not (accept file columns, keep the slug a table was imported under, and their tests).

Backend:

- `lib/Controller/ManifestController.php` (shared with #3451, #3452, #3458, #3459)
- `lib/Manifest/application-manifest.v1.schema.json` (shared with #3444, #3452, #3458)
- `lib/Service/ManifestService.php` (shared with #3427, #3444, #3451, #3452, #3473)
- `lib/Service/ManifestValidator.php`

Tests:

- `tests/unit/Controller/ManifestControllerTest.php` (shared with #3451, #3458, #3459)
- `tests/unit/Service/ManifestServiceTest.php` (shared with #3427, #3444, #3452, #3473)
- `tests/unit/Service/ManifestValidatorTest.php`
- `tests/unit/res/manifest/example-application.json`

Docs, data and screenshots:

- `screenshots/proto-3450/` (4 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/routes.php`, `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 4facd0d01 | feat(manifest): detail and form pages carry their table and form steps |
| c9c3632e0 | fix(manifest): a page slug in a manifest takes no hyphens, as the page service requires |
| 0d57c6e0c | fix(applications): no null array offset on page export, and the import docblock names Application |
| 7e7fce9f0 | fix(manifest): carry a json column's schema and a file column's types (inferred) (new since fd7429c92) |
| 916aee69e | fix(manifest): leave unique out of the export when it is off (inferred) (new since fd7429c92) |

Commits of the prototype branch dated 30 December (merged in the second round):

- fc95b15e2 feat(manifest): name the application and its tables by their stored slugs
- ffb0ec667 test(manifest): the bad-slug message names the widened slug pattern
- 1ac2703d9 feat(manifest): derive table and application slugs in the stored slug form
- 1e966b7d0 fix(manifest): export the columns in the order of their table
- 8fe598f18 chore(openapi): regenerate openapi-full.json after the merge of proto/base

Tests that cover it:

- Unit (PHP): ManifestControllerTest, ManifestServiceTest, ManifestValidatorTest, example-application.json
- Playwright: none of its own
- Newman: "8 Builder exports the application and imports it as a copy" (inferred from tests/COVERAGE.md)

## #3451 Import a manifest with a preview of the changes

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3451-manifest-import`, fork PR #105 (stacked on #3450; merged twice, the second time on 30 December)
- Branch state: the branch was rewritten after #3459 and #3461 (since cut) branched from it. Eleven earlier versions of its commits reached integration through those two branches; they are attributed here.
- Depends on: #3450 (branch base). #3452 and #3459 are stacked on it.
- Open points: #3468 for the links part of a delete (not on integration).

Backend:

- `lib/Controller/ManifestController.php` (shared with #3450, #3452, #3458, #3459)
- `lib/Service/ManifestImportService.php` (shared with #3427, #3444, #3452, #3473)
- `lib/Service/ManifestService.php` (shared with #3427, #3444, #3450, #3452, #3473; inferred: earlier version of the branch, carried in by #3459 and the cut #3461)

Tests:

- `tests/unit/Controller/ManifestControllerTest.php` (shared with #3450, #3458, #3459)
- `tests/unit/Service/ManifestImportServiceTest.php` (shared with #3427, #3444, #3452, #3473)

Docs, data and screenshots:

- `screenshots/proto-3451/` (15 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/routes.php`, `lib/Service/ContextService.php`, `lib/Service/GridWidgetTypes.php`, `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`, `tests/unit/Service/GridWidgetTypesTest.php`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| ac7d4ed62 | fix(manifest): copy rows on the same instance, take settings and sidebars along, plan what the import does |
| dc29254d1 | fix(manifest): the plan types name the row counts |
| 47a0dec5f | fix(manifest): an application imported as a copy takes the next free slug |
| d15b4e41d | chore(openapi): regenerate for the manifest import parameters |

Commits of the prototype branch dated 30 December (merged in the second round):

- cfef3ba36 feat(manifest): an imported application and its new tables keep the manifest slug
- 733d93ddf fix(manifest): the import leaves out widgets that show a file
- 572a035ad chore(openapi): regenerate for the optional manifest parameter
- 609780aa9 fix(manifest): plan keep for settings a column stores on its own, match hyphenated slugs, copy under a free slug

Tests that cover it:

- Unit (PHP): ManifestControllerTest, ManifestImportServiceTest
- Playwright: none of its own
- Newman: "8 Builder exports the application and imports it as a copy" (inferred from tests/COVERAGE.md)

## #3452 Rows as optional data in a manifest

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3452-manifest-rows`, fork PR #117 (stacked on #3451)
- Depends on: #3451 (branch base), row uuids and the object shape on `proto/base`.
- Open points: none known.

Backend:

- `lib/Controller/ManifestController.php` (shared with #3450, #3451, #3458, #3459)
- `lib/Db/RowSleeve.php`
- `lib/Manifest/application-manifest.v1.schema.json` (shared with #3444, #3450, #3458)
- `lib/Service/ManifestImportService.php` (shared with #3427, #3444, #3451, #3473)
- `lib/Service/ManifestService.php` (shared with #3427, #3444, #3450, #3451, #3473)

Tests:

- `tests/unit/Db/RowSleeveMapperTest.php`
- `tests/unit/Db/RowSleeveTest.php`
- `tests/unit/Service/ManifestImportServiceTest.php` (shared with #3427, #3444, #3451, #3473)
- `tests/unit/Service/ManifestServiceTest.php` (shared with #3427, #3444, #3450, #3473)

Docs, data and screenshots:

- `screenshots/proto-3452/` (9 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| d50339d05 | fix(audit): rows written by a manifest import start with a create entry |
| ac7d4ed62 | fix(manifest): copy rows on the same instance, take settings and sidebars along, plan what the import does |
| f947692b5 | fix(manifest): a manifest row may carry a UUID of any version |
| 36e89894c | fix(rows): a table archive keeps an imported row UUID of any version (inferred) |

Commits of the prototype branch dated 30 December (merged in the second round):

- b1c80e664 fix(manifest): copy rows on the same instance, write cells under the rows API names, check row uuids
- 2883bdb15 chore(openapi): regenerate openapi-full.json after the merge of proto/base
- 67904b186 fix(manifest): a manifest row may carry a UUID of any version

Tests that cover it:

- Unit (PHP): RowSleeveMapperTest, RowSleeveTest, ManifestImportServiceTest, ManifestServiceTest
- Playwright: none of its own
- Newman: "8 Builder exports the application and imports it as a copy" (inferred from tests/COVERAGE.md)

## #3457 Save an application as a template and create from it

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3457-app-templates`, fork PR #123 (stacked on #3452)
- Depends on: #3450, #3451, #3452.
- Open points: none known. Rows when creating an application from a saved template are now covered by a test (6a95bcff7). The shipped example applications are #3458 code, not this issue's.

Backend:

- `lib/Controller/AppTemplateController.php`
- `lib/Db/AppTemplate.php`
- `lib/Db/AppTemplateMapper.php`
- `lib/Listener/UserDeletedListener.php` (shared with #3465)
- `lib/Service/AppTemplateService.php`

Frontend:

- `src/modules/modals/CreateContext.vue`
- `src/modules/modals/EditContext.vue`

Migrations:

- `lib/Migration/Version3000Date20261219073000.php`

Tests:

- `playwright/e2e/context-templates.spec.ts`
- `tests/unit/Listener/UserDeletedListenerTest.php` (shared with #3465)
- `tests/unit/Service/AppTemplateServiceTest.php`

Docs, data and screenshots:

- `screenshots/proto-3457/` (2 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `appinfo/routes.php`, `lib/ResponseDefinitions.php`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 8150b2059 | feat(templates): the create application dialog offers the examples (inferred) |
| 26df30fe6 | fix(templates): the template mapper names its table like the other mappers |
| 6a95bcff7 | test(templates): a new application from a template gets the template's rows (new since fd7429c92) |
| 286476fa0 | fix(templates): type the missing groups a new application from a template reports (inferred) (new since fd7429c92) |

Commits of the prototype branch dated 30 December (merged in the second round):

- 82ae31955 fix(templates): the template mapper names its table like the other mappers

Tests that cover it:

- Unit (PHP): UserDeletedListenerTest, AppTemplateServiceTest
- Playwright: context-templates.spec.ts
- Newman: "1 Builder creates the application from the example" (inferred from tests/COVERAGE.md)

## #3458 Export and import an application as a ZIP with its data

- Reviewer side: both (backend: Robert, frontend: Remko)
- Prototype branch: `proto/3458-application-zip`, fork PR #138 (stacked on #3452)
- Depends on: #3452 (branch base), #3421 for the files part.
- Open points: no round trip between two real instances yet. The shipped examples under `templates/applications/` and the "Create application" entry came with this branch and were extended on integration; they may be better cut as their own upstream pull request.

Backend:

- `lib/Controller/ApplicationTemplateController.php`
- `lib/Controller/ManifestController.php` (shared with #3450, #3451, #3452, #3459)
- `lib/Manifest/application-manifest.v1.schema.json` (shared with #3444, #3450, #3452)
- `lib/Service/ApplicationArchiveLayout.php`
- `lib/Service/ApplicationArchiveService.php`
- `lib/Service/ApplicationTemplateService.php`

Frontend:

- `src/file-actions.js`
- `src/modules/modals/ImportApplicationFile.vue`
- `src/modules/modals/Modals.vue` (shared with #3448)
- `src/modules/navigation/partials/NavigationContextItem.vue` (shared with #3466)
- `src/modules/navigation/sections/Navigation.vue`

Migrations:

- `lib/Migration/RegisterApplicationFileType.php`

Tests:

- `playwright/e2e/application-file-import.spec.ts` (from a fix commit on integration)
- `playwright/e2e/context-navigation.spec.ts` (from a fix commit on integration)
- `playwright/e2e/context.spec.ts` (from a fix commit on integration)
- `playwright/e2e/journey-builder.spec.ts` (from a fix commit on integration)
- `tests/unit/Controller/ApplicationTemplateControllerTest.php`
- `tests/unit/Controller/ManifestControllerTest.php` (shared with #3450, #3451, #3459)
- `tests/unit/Migration/RegisterApplicationFileTypeTest.php`
- `tests/unit/Service/ApplicationArchiveLayoutTest.php`
- `tests/unit/Service/ApplicationArchiveServiceTest.php`
- `tests/unit/Service/ApplicationTemplateServiceTest.php`

Docs, data and screenshots:

- `examples/asset-management.manifest.json` (from a fix commit on integration)
- `examples/case-management.manifest.json` (from a fix commit on integration)
- `templates/applications/asset-management/application.json`
- `templates/applications/asset-management/files/photos/delivery-van.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/electric-cargo-bike.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/laptop-14-inch.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/laptop-16-inch.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/meeting-table.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/phone-field-service.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/phone-reception.png` (from a fix commit on integration)
- `templates/applications/asset-management/files/photos/standing-desk.png` (from a fix commit on integration)
- `templates/applications/asset-management/pages.json`
- `templates/applications/asset-management/rows/assets.json` (from a fix commit on integration)
- `templates/applications/asset-management/rows/locations.json`
- `templates/applications/asset-management/tables/assets.json`
- `templates/applications/asset-management/tables/locations.json`
- `templates/applications/case-management/application.json`
- `templates/applications/case-management/pages.json`
- `templates/applications/case-management/rows/case-types.json`
- `templates/applications/case-management/rows/cases.json` (from a fix commit on integration)
- `templates/applications/case-management/tables/case-types.json`
- `templates/applications/case-management/tables/cases.json`
- `templates/applications/meeting-actions/application.json`
- `templates/applications/meeting-actions/pages.json`
- `templates/applications/meeting-actions/rows/actions.json`
- `templates/applications/meeting-actions/rows/meetings.json`
- `templates/applications/meeting-actions/tables/actions.json`
- `templates/applications/meeting-actions/tables/meetings.json`
- `screenshots/proto-3458/` (9 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `appinfo/info.xml`, `appinfo/routes.php`, `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 0804b0eda | feat(templates): the case-management example keeps documents, parties and a department per case |
| 9d2ee8593 | feat(templates): the asset-management example keeps a photo, documents and a category per asset |
| b773f4a1c | feat(templates): both example applications open on a Home page |
| 5fe787bf2 | feat(templates): the example Home pages show the number of cases and the total asset value |
| 6883c55cf | feat(templates): the example applications open a case or asset on its own page and register one through a form |
| e146f5332 | feat(templates): a case type lists its cases and a location lists its assets |
| 98fa8b2ba | feat(templates): the example Home pages chart cases per status and asset value per category |
| c2815dcc4 | feat(templates): the case-management Home counts open cases only |
| 09e78cc14 | fix(templates): the example Home is the application's start page, not a second Home tab |
| 8de86266d | feat(templates): the case example ships eight cases across both types and every status |
| b7c1a322b | feat(templates): the asset example has coordinates on its locations and a map on Home |
| d69bc4d0b | feat(templates): name an application made from an example, and open it when it is made |
| 8150b2059 | feat(templates): the create application dialog offers the examples (inferred) |
| 090e2e44e | feat(templates): the asset example ships eight assets across its locations and categories |
| 92a6d94dd | fix(navigation): show a "Create application" entry next to the import entry |
| 9dc977c5e | fix(archive): name the download after the application, copy files only for inserted rows, register the file type on install |
| 516647121 | feat(templates): the meeting actions example ships meetings, actions and a Home page |
| 4a494eecb | feat(archive): the import of an application file asks the name of the new application |
| 691dc2fb7 | feat(templates): case management takes reports by public link, asset cards show the photo |
| 1c7407dfc | feat(templates): case management ships a view of the viewer's own departments |
| e8821e958 | test(journey-builder): the Create application entry has visible text |
| 8b77be372 | feat(templates): the asset example ships a photo for every asset (new since fd7429c92) |

Commits of the prototype branch dated 30 December (merged in the second round):

- 8f5001825 chore(openapi): regenerate openapi-full.json for the merged routes
- 655b09a3c fix(archive): name the download after the application, copy files only for inserted rows, register the file type on install
- e0520c70d fix(archive): the download is named after the application
- 36a5f4833 feat(templates): the meeting actions example ships meetings, actions and a Home page

Tests that cover it:

- Unit (PHP): ApplicationTemplateControllerTest, ManifestControllerTest, RegisterApplicationFileTypeTest, ApplicationArchiveLayoutTest, ApplicationArchiveServiceTest, ApplicationTemplateServiceTest
- Playwright: application-file-import.spec.ts, context-navigation.spec.ts, context.spec.ts, journey-builder.spec.ts
- Newman: "1 Builder creates the application from the example", "8 Builder exports the application and imports it as a copy" (inferred from tests/COVERAGE.md)

## #3459 Import an application from another builder's manifest

- Reviewer side: backend (Robert)
- Prototype branch: `proto/3459-buildiq-manifest`, fork PR #139 (stacked on #3451)
- Depends on: #3451 (branch base), stored slugs of #3450 and #3451 (fix 209a7c598).
- Open points: none known.

Backend:

- `lib/Controller/ManifestController.php` (shared with #3450, #3451, #3452, #3458)
- `lib/Service/BuildiqManifestConverter.php`

Tests:

- `tests/unit/Controller/ManifestControllerTest.php` (shared with #3450, #3451, #3458)
- `tests/unit/Service/BuildiqManifestConverterTest.php`
- `tests/unit/res/manifest/buildiq-example-package.json`

Docs, data and screenshots:

- `docs/buildiq-manifest-mapping.md`
- `screenshots/proto-3459/` (7 files)

Shared hub files this issue also changes (see "Only on integration", hub files): `openapi-full.json`, `openapi.json`, `src/types/openapi/openapi.ts`

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| 209a7c598 | fix(buildiq): a second import updates the application, and the mapping reports what it changes |

Commits of the prototype branch dated 30 December (merged in the second round):

- fa0c92cd8 fix(buildiq): report formats and icons Tables leaves out, title menu items, keep property words, take buildiq on the application routes
- 2b302a3a9 chore(openapi): regenerate for the buildiq source on the application routes and the merge of proto/base

Tests that cover it:

- Unit (PHP): ManifestControllerTest, BuildiqManifestConverterTest, buildiq-example-package.json
- Playwright: none of its own
- Newman: no journey folder exercises it

## #3423 Acceptance paths for applications in Playwright

- Reviewer side: tests (both reviewers)
- Prototype branch: `proto/3423-acceptance-paths` (path 1, fork PR #132), `proto/3423-path-2` (#134), `proto/3423-path-4` (#133), `proto/3423-path-5` (no PR); path 3 as c64d00473 on integration from `proto/3423-path-3` (#136)
- Depends on: every issue its paths walk: path 1 the application and its pages, path 2 every widget type, path 3 the data model and the manifest (#3420, #3421, #3450, #3451), path 4 #3422 and #3431, path 5 the detail page (#3435, #3436, #3448).
- Open points: paths 6 and 7 have no spec of their own; the journeys under "Only on integration" walk them. Four commits of `proto/3423-path-3` are not on the branch (see #3450).

Tests:

- `playwright/e2e/acceptance-path-1-application.spec.ts`
- `playwright/e2e/acceptance-path-2-page-widgets.spec.ts`
- `playwright/e2e/acceptance-path-3-data-model.spec.ts` (from a fix commit on integration)
- `playwright/e2e/acceptance-path-4-server-list.spec.ts`
- `playwright/e2e/acceptance-path-5-detail-page.spec.ts`

Docs, data and screenshots:

- `screenshots/proto-3423/` (6 files)

Fix commits on integration after the merge:

| Commit | Subject |
|---|---|
| c64d00473 | test(manifest): acceptance path 3, a data model exported and imported (new since fd7429c92) |

Prototype branch commits that reached the branch after fd7429c92:

- f7167aa51 test(applications): acceptance path 1, an application at its address with its pages as navigation (from `proto/3423-acceptance-paths`)
- 37e14d316 test(applications): acceptance path 4, a server-side list with counts and sums on a page (from `proto/3423-path-2`)
- 38a3ce0d4 test(applications): acceptance path 2, a page designed with every widget type (from `proto/3423-path-2`)
- 4567f2a56 test(applications): run acceptance path 2 at 360 px (from `proto/3423-path-2`)
- e3d759c13 test(detail): acceptance path 5, one walk over a detail page (from `proto/3423-path-5`)
- d00bccce7 docs(applications): screenshots of acceptance path 4 at 1280 and 360 px (from `proto/3423-path-4`)
- 7c077f8f7 docs(applications): screenshots of acceptance path 1 at 1280 and 360 px (from `proto/3423-acceptance-paths`)

Tests that cover it:

- Unit (PHP): none of its own
- Playwright: acceptance-path-1-application.spec.ts, acceptance-path-2-page-widgets.spec.ts, acceptance-path-3-data-model.spec.ts, acceptance-path-4-server-list.spec.ts, acceptance-path-5-detail-page.spec.ts
- Newman: every folder: the journeys walk the paths as a whole (see the acceptance path table in tests/COVERAGE.md)

## Only on integration

Code here belongs to no single issue. It exists where prototypes meet, or it is the test set-up of the branch as a whole. Each group says where it has to go.

### Hub files

Files that more than six issues change. Each upstream pull request takes its own hunks of these files; regenerate the OpenAPI files and `src/types/openapi/openapi.ts` per pull request rather than copying them.

| File | Issues |
|---|---|
| `appinfo/info.xml` | #3421, #3427, #3430, #3435, #3437, #3438, #3439, #3440, #3443, #3453, #3455, #3456, #3457, #3458, #3464, #3465, #3475, #3476 |
| `appinfo/routes.php` | #3420, #3421, #3450, #3451, #3457, #3458, #3466, #3467 |
| `lib/Controller/ContextPageController.php` | #3426, #3427, #3433, #3435, #3437, #3449, #3453, #3455, #3456, #3466, #3475, #3479 |
| `lib/Controller/RowOCSController.php` | #3420, #3431, #3432, #3438, #3439, #3440, #3441, #3442, #3447 |
| `lib/Db/Page.php` | #3435, #3437, #3449, #3453, #3455, #3456, #3475 |
| `lib/Db/PageMapper.php` | #3435, #3437, #3444, #3449, #3453, #3455, #3456, #3465 |
| `lib/ResponseDefinitions.php` | #3425, #3426, #3427, #3431, #3435, #3436, #3437, #3439, #3440, #3441, #3442, #3443, #3446, #3453, #3455, #3456, #3457, #3470, #3471, #3473, #3475, #3479 |
| `lib/Service/ContextService.php` | #3426, #3427, #3428, #3433, #3435, #3438, #3443, #3451, #3453, #3455, #3456, #3465, #3473, #3479 |
| `lib/Service/GridWidgetTypes.php` | #3422, #3425, #3426, #3427, #3428, #3431, #3432, #3433, #3435, #3445, #3446, #3447, #3451, #3470, #3471, #3473, #3479 |
| `lib/Service/PageService.php` | #3427, #3433, #3435, #3437, #3438, #3444, #3449, #3453, #3456, #3465, #3473, #3475 |
| `openapi-full.json` | #3420, #3426, #3427, #3431, #3438, #3440, #3444, #3446, #3449, #3450, #3451, #3452, #3458, #3459, #3473 |
| `openapi.json` | #3420, #3421, #3425, #3426, #3427, #3431, #3432, #3433, #3435, #3436, #3437, #3438, #3439, #3440, #3441, #3442, #3443, #3446, #3447, #3449, #3450, #3451, #3452, #3453, #3455, #3456, #3457, #3458, #3459, #3466, #3467, #3470, #3471, #3473, #3475, #3479 |
| `src/modules/grid/GridWidget.vue` | #3422, #3425, #3428, #3431, #3445, #3446, #3447, #3453, #3470, #3471, #3473, #3479 |
| `src/modules/grid/SchemaForm.vue` | #3425, #3426, #3427, #3431, #3470, #3471, #3473, #3479 |
| `src/modules/grid/gridLayout.js` | #3435, #3437, #3449, #3453, #3456, #3471, #3473, #3479 |
| `src/modules/grid/widgetRegistry.js` | #3425, #3426, #3427, #3428, #3431, #3432, #3433, #3435, #3445, #3446, #3447, #3473 |
| `src/pages/Context.vue` | #3435, #3436, #3437, #3438, #3448, #3449, #3453, #3455, #3456, #3476 |
| `src/types/openapi/openapi.ts` | #3420, #3421, #3425, #3426, #3427, #3431, #3432, #3433, #3435, #3436, #3437, #3438, #3439, #3440, #3441, #3442, #3443, #3446, #3447, #3449, #3450, #3451, #3452, #3453, #3455, #3456, #3457, #3458, #3459, #3466, #3467, #3470, #3471, #3473, #3475, #3479 |
| `tests/unit/Controller/ContextPageControllerTest.php` | #3422, #3425, #3426, #3427, #3428, #3431, #3432, #3433, #3435, #3445, #3446, #3447, #3455, #3456, #3470, #3479 |
| `tests/unit/Controller/RowOCSControllerTest.php` | #3431, #3432, #3439, #3440, #3441, #3442, #3447 |
| `tests/unit/Service/ContextPagesRoundTripTest.php` | #3422, #3427, #3428, #3431, #3433, #3435, #3443, #3453, #3455, #3456, #3465, #3471, #3473, #3479 |
| `tests/unit/Service/ContextServiceTest.php` | #3422, #3426, #3427, #3428, #3431, #3432, #3433, #3435, #3438, #3443, #3446, #3447, #3453, #3456, #3465, #3470, #3473, #3475, #3479 |
| `tests/unit/Service/GridWidgetTypesTest.php` | #3422, #3425, #3426, #3427, #3428, #3431, #3432, #3433, #3435, #3445, #3446, #3447, #3451, #3470, #3471, #3473, #3479 |
| `tests/unit/Service/MenuServiceTest.php` | #3433, #3437, #3438, #3443, #3444, #3453, #3465, #3473, #3479 |
| `tests/unit/Service/PageServiceTest.php` | #3427, #3432, #3433, #3435, #3437, #3438, #3449, #3453, #3456, #3465, #3473, #3475 |

### Merges of proto/base

Two commits brought `proto/base` (the aggregation stack) into integration by hand before the real merge. What they changed beyond `proto/base` is constructor and parameter glue between base and the prototypes. Goes nowhere upstream on its own: each pull request is cut against the upstream base of its day.

| Commit | Subject |
|---|---|
| 5d03e6a34 | chore(integration): partial merge of proto/base into proto/integration |
| a42b8bb24 | chore(integration): finish merging proto/base into proto/integration |

Files:

- `lib/Service/AggregationService.php`
- `src/shared/utils/formatDefinitions.js`
- `src/shared/utils/formatRules.js`
- `src/shared/utils/formatValidation.js`
- `tests/unit/Db/Row2MapperFilterTest.php`
- `tests/unit/Service/RowServiceUpdateAliasTest.php`

### Fixes where prototypes meet

Defects that only appear once two or more prototypes are combined, or that sit in shared code no single issue owns. Each goes into the upstream pull request that lands second of the issues it touches, or into its own small pull request. The default-status pair (535965c44, cd8417603) and the stars default (bd716ed6e) follow the server-side column defaults of #3437 and #3438.

| Commit | Subject |
|---|---|
| 419b34cd3 | fix(context): the application header leaves a phone screen to the content |
| ff9057fc0 | fix(rows): an api/2 row update takes data keyed by column id |
| bd716ed6e | fix(stars): seed the default of a new row from a watcher |
| 72f10fc3a | fix(api): refusals of OCS routes carry a message |
| f9a805999 | fix(applications): the create route answers the application as the read does |
| 535965c44 | fix(widgets): a detail page shows the default option of a selection without a cell |
| cd8417603 | fix(rows): "is not equal" counts rows that hold the column default |
| e412ed775 | fix(sharing): refuse a share with an account or group that does not exist |
| c22f7dda8 | fix(api): answer a call to api/2 without sign-in with 401 |
| 57b19b992 | fix(api): read the request path for the user id only when there is a request |

Five commits came in through the branches of #3461 and #3463, which were cut on 31 December 2026. They stay because they fix shared code: the views of a table loaded for the user the caller names (any caller without a session user), and the search field name and pagination row of the table widget of #3422 and #3430, whose paging spec finds the search field by that name. The last one lets Playwright run against a server that is already running, which the whole suite uses. Suggested home: 5d1aae9ae on its own small pull request, 351028e4b, dc00cb773 and 0582d5fd4 with #3422, cc9d0e0b0 with the Playwright set-up.

| Commit | Subject |
|---|---|
| 5d1aae9ae | fix(tables): load a table's views for the user the caller names |
| 351028e4b | fix(a11y): each table widget's search field names its table |
| dc00cb773 | fix(table): the pagination row wraps instead of clipping on narrow screens |
| 0582d5fd4 | test(e2e): table search field name and pagination row at 360 px |
| cc9d0e0b0 | test(e2e): run the Playwright suite against a server that is already running |

Files:

- `lib/Helper/ApiUserId.php`
- `lib/Helper/GroupHelper.php`
- `src/shared/components/ncTable/partials/rowTypePartials/NumberStarsForm.vue`
- `tests/unit/Helper/ApiUserIdTest.php`
- `lib/Service/TableService.php` (5d1aae9ae)
- `playwright.config.ts` (cc9d0e0b0)
- `playwright/e2e/table-search-and-pagination.spec.ts` (0582d5fd4)
- `src/shared/components/ncTable/partials/SearchForm.vue` (351028e4b)
- `src/shared/components/ncTable/sections/Options.vue` (351028e4b)
- `src/shared/components/ncTable/sections/PaginationBlock.vue` (dc00cb773)
- `tests/unit/Service/TableServiceEnhanceForUserTest.php` (5d1aae9ae)

### The cut of #3461 and #3463

Two commits remove the code of generating an installable app from the branch. They change no file in the diff against `proto/base` beyond taking the code out again; nothing of them goes upstream.

| Commit | Subject |
|---|---|
| 8b5a0d01c | refactor(contexts): remove generating an installable app from an application |
| 3fbefd91e | refactor(contexts): remove the shell and title of a generated app |

### Journeys: Newman and Playwright

The end-to-end test set of the two example applications: the Newman collection under `tests/postman/` with its workflow, the Playwright journey specs and `tests/COVERAGE.md`. It walks many issues at once. Suggested home: one upstream pull request after the issues it walks, or kept on the fork as the acceptance suite.

| Commit | Subject |
|---|---|
| 00b45860c | test(journeys): walk both example applications through api/2 with Newman |
| 7d75aa5a5 | test(applications): walk an example application: search, submit, detail and related rows |
| 7296442ac | ci(journeys): run the Newman journeys on a Nextcloud with PostgreSQL |
| 5160c88b7 | docs(journeys): coverage table of the use cases and journeys |
| 3b44abe96 | test(journeys): read the table slugs from the manifest, and the shipped assets |
| 94e24dc2b | test(journeys): walk both example applications in the browser as builder, user and reader |
| be7233fa4 | test(newman): the case example has five pages since Report a case |
| d9979a256 | test(applications): read the case types table of the example by its current slug |
| 38a71805c | test(journeys): drop the expected failure marks that fixes turned green |
| 31098ecb9 | test(journeys): the copy on another account holds the rows again |
| ee4f19e46 | test(journeys): read the application file before its request context closes |
| c6caaea73 | test(journeys): a card and a form for a reader pass now that their fix landed (story reference removed) |
| d2079bc1a | test(journeys): the sign-in, share and column delete steps pass as ordinary tests |
| fd7429c92 | test(newman): unlink and link a row again through the row update |

Files:

- `.github/workflows/newman.yml`
- `playwright/e2e/context-example-walk.spec.ts`
- `playwright/e2e/journey-builder.spec.ts`
- `playwright/e2e/journey-reader.spec.ts`
- `playwright/e2e/journey-user.spec.ts`
- `playwright/support/journeys.ts`
- `tests/COVERAGE.md`
- `tests/README.md`
- `tests/postman/app-passwords.sh`
- `tests/postman/build-collection.mjs`
- `tests/postman/fixtures/journey.tablesapp`
- `tests/postman/run.mjs`
- `tests/postman/tables-app-builder.postman_collection.json`
- `tests/postman/tables-app-builder.postman_environment.json`
- `tests/postman/use-cases.json`

### Test wiring where prototypes meet

Unit tests that build services with the constructor arguments of the combined prototypes, and phpunit and Behat clean-ups. Each upstream pull request keeps the test change that matches its own constructor; the rest disappears.

| Commit | Subject |
|---|---|
| 11de6ee5a | test(rows): two tests build ImportService and RowService with their merged dependencies |
| b57b68786 | test: build the services with the arguments and shapes the merged prototypes give them |
| 04b0b27ca | chore: remove the phpunit configurations that point at folders that do not exist |
| b3b49bf50 | test(integration): the Behat context implements Context again, and the csv helper passes its escape |
| 82cbf3600 | test(applications): read the node relations and table slugs in the shape the API answers |
| 77d37cad5 | test(middleware): pass WidgetFileTypes to ContextPageController |
| 2094c5ac4 | test(db): the real column mapper carries the selection default |
| 84c93bc71 | test: the relation extender test imports IConfig again |
| 56dbe509c | test: the column tests build ColumnService as proto/integration declares it |

Files:

- `.nextcloudignore`
- `phpunit.integration.xml`
- `phpunit.xml`
- `tests/unit/Db/Row2MapperTestDependencies.php`

### Example exports and screenshots

Exports of the example applications after a live import (`examples/`) and screenshots of both use cases. Evidence for the reviewers, not code; leave out of the upstream pull requests unless a maintainer asks for them.

| Commit | Subject |
|---|---|
| e0a9f0f58 | docs(examples): the case-management and asset-management applications as exported after a live import |
| c5b5ceb09 | docs(screenshots): the example applications after a live import |
| f39bd0972 | docs(examples): re-export the example applications with Home on the start page |
| a13fd789e | docs(screenshots): retake the example applications with Home on the start page |
| 325c38d05 | docs(screenshots): every need of both example applications at 1280 and 360 px |
| bf3b0382d | docs(screenshots): a department member sees only the cases of their department |
| b083b89ad | docs(screenshots): the open-case count and the default status on the detail page |
| f2dd738d1 | docs(screenshots): Home counts six open cases since the default-status fix |
| fd88afe34 | docs(screenshots): retake the asset and case example Home pages |

Files:

- `screenshots/proto-1394/README.md`
- `screenshots/integration/` (32 images)
- `screenshots/proto-1335/` (5 images)
- `screenshots/proto-1394/` (4 images)

### Style, licensing and generated files

Import sorting, eslint and php-cs-fixer runs, licence headers, REUSE entries and regenerated OpenAPI output over files of many issues. Re-run the tools per pull request instead of copying these.

| Commit | Subject |
|---|---|
| 706c0a2e1 | style: new files use the legal comment copyright header |
| 4612a0614 | chore(openapi): regenerate after merging proto/integration |
| 3ddc6db2f | style: sort the imports the merges left unsorted |
| c11db9f80 | style: sort imports across lib and tests for php-cs |
| b2378895b | chore(openapi): regenerate the TypeScript types after the merge |
| 0b7b36fe4 | chore(reuse): every prototype and integration screenshot folder is licensed |
| 9e8344e2f | chore(reuse): the prototype fixtures, schema and test resources are licensed |
| 8a08bb329 | chore(openapi): regenerate the specification and its types |
| cf2140e27 | style: php-cs-fixer on GridWidgetTypes |
| e4f21bd18 | style: eslint on the files written today |
| b4c409353 | style: eslint --fix on the copyright headers |
| 0f394e2e8 | style(e2e): legal comment headers in the new Playwright specs |

Files:

- `playwright/e2e/column-tag.spec.ts`
- `playwright/e2e/context-tabs-widget.spec.ts`
- `src/shared/components/ncTable/mixins/columnsTypes/tag.js`
- `src/shared/utils/rovingTabs.js`
- `src/store/tags.js`

## Not on the branch

These issues have no code on `proto/review-2026-12-31`. Their prototype branches, where they exist, are reviewed on their own fork pull requests.

| Issue | Prototype | State |
|---|---|---|
| #3454 Actions on pages and widgets | `proto/3454-page-actions`, #118 | None of its 29 commits are on the branch. |
| #3460 Screenshots at desktop and phone width | none | No branch. |
| #3461 Generate an installable app from an application | `proto/3461-application-app-zip`, #145 (closed) | Cut from the branch on 31 December 2026 (8b5a0d01c). |
| #3462 Install a generated app on a clean instance | `proto/3462-app-package-install-test`, #146 (closed) | Four commits not on the branch; the rest came through #3461 and #3463 and was cut with them. |
| #3463 A generated app opens its application in the Tables shell | `proto/3463-generated-app-shell`, #147 (closed) | Cut on 31 December 2026 (3fbefd91e). Four of its commits stay, see "Fixes where prototypes meet". |
| #3468 Link a row to objects in other apps | `proto/3468-object-links`, #94 | None of its commits are on the branch. #3434, #3435 and #3436 wait for it (Linked tab). |
| #3469 Index page type | none | No branch. |
| #3472 Nextcloud widgets on a page | none | No branch. |
| #3473 week strip and timeline | `proto/3473-week-strip` #156, `proto/3473-timeline` #159 | Not on the branch; only the stages part is. |
| #3474 Detail page widgets | `proto/3474-page-widgets` #142, `proto/3474-quick-log` #143, `proto/3474-location` | Their own commits are not on the branch. |
| #3475 other page types | `proto/3475-more-page-types` #106, `proto/3475-files-page` #122 | Not on the branch; only the roadmap page type is (see #3475). |
| #3477 List page from the component library | none | No branch. |
| #3478 Tags, notes, tasks and next step cards | `proto/3478-row-tags`, #160 | Five commits not on the branch (row tags). |
| #3480 Application designer | none | No branch. |
| #3481 Row dialogs and mass actions | none | No branch. |

Other branches with commits that are not on the branch: `proto/3423-path-3` (four manifest commits, see #3450), `proto/3432-chart-widgets` and `proto/3437-form-page` (cherry-picks of fixes the branch already has), and fork PR #152 (`proto/fix-reader-row-actions-cell`, a reader's rows keep the actions cell).

## Placement check

Run by `check.py` against the diff of `origin/proto/base` and `origin/proto/review-2026-12-31` (0f394e2e8).

| Count | Value |
|---|---|
| Files in the diff | 964 |
| Placed in at least one section | 964 |
| Placed in more than one section | 218 |
| Unplaced | 0 |
| Issue sections | 49 |

Unplaced: none.
