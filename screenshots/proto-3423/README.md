# Screenshots for nextcloud/tables#3423, acceptance path 4

Taken in Chromium at the end of the test "A page shows the count and the sum, and its list pages through the server" in `playwright/e2e/acceptance-path-4-server-list.spec.ts`, on a fresh Nextcloud 35.0.4 with this branch built and enabled.

| File | What it shows |
| --- | --- |
| `proto-3423-path-4-1280.png` | At 1280 px: the application's Orders page with the stat widgets "All orders" (30) and "Open revenue" (240, the sum of the open orders), and the Order list data widget on page 2 of 3 after Next page, which asked the server for `page=2&limit=10`. |
| `proto-3423-path-4-360.png` | The same page at 360 px width, after the same steps. |

The other path 4 tests check the server listing (sort, filters, search, paging) and a reader's 403 on every write through the API; their request and response checks are in the spec itself.
