# Screenshots for nextcloud/tables#3423, acceptance path 1

Taken in Chromium at the end of the tests in `playwright/e2e/acceptance-path-1-application.spec.ts`, run on 31 December 2026 on a fresh Nextcloud 35.0.4 with proto/3423-path-4 built and enabled (all four path 1 tests and all three path 4 tests pass on that one base).

| File | What it shows |
| --- | --- |
| `proto-3423-path-1-1280-start-page.png` | At 1280 px: the application the owner created in the UI, opened at `/apps/tables/app/{id}` on its start page, with Home selected in the page bar and the table in its widget. |
| `proto-3423-path-1-1280-added-page.png` | At 1280 px: a page "Overview" added to the application, shown in the page bar and opened from there. |
| `proto-3423-path-1-360-start-page.png` | The start page at 360 px width: the page bar and the start page fit, with no sideways scroll. |

The reader test (403 on PUT and DELETE of the application, POST of a page and PATCH of a page) is an API check; its requests and expected statuses are in the spec.
