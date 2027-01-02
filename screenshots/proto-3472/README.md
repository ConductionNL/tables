# Dashboard widget on a page, API check (slice 1)

No screenshot: the page editor and the page were not opened in a browser in this slice. The two routes were called on the sandbox Nextcloud 35 with the app enabled from this branch.

## Request and response

`GET /ocs/v2.php/apps/tables/api/2/dashboard-widgets`, as the owner (`admin`):

    200 {"ocs":{"meta":{"status":"ok","statuscode":200},"data":[{"id":"activity","title":"Recent activity","iconClass":"icon-activity","url":"http://127.0.0.1:8080/index.php/apps/activity/"}, {"id":"files-favorites", ...}, {"id":"user_status", ...}]}}

Only enabled widgets that answer items through the Dashboard API are listed.

`GET .../dashboard-widgets/activity/items?limit=3`, as `admin`: `200` with `data: []` (no activity yet).

`GET .../dashboard-widgets/user_status/items?limit=2`, as the reader `reader` (a user without any share in Tables): `200`, the items are read for that user only.

`GET .../dashboard-widgets/nope/items`, as `admin`: `404`, "A not found error occurred".

`GET .../dashboard-widgets` without credentials: `401`.
