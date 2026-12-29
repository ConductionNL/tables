# Screenshots of the list page prototype

Taken by `playwright/e2e/context-list-page.spec.ts` on Nextcloud 35.

- `add-list-page-1280.png`: the "Add page" dialog at 1280 px with "List of rows" chosen, a table picked in "Table or view" and the title filled in.
- `add-list-page-360.png`: the same dialog at 360 px; the three page types wrap and every field stays in the width.

The list itself is not drawn yet: a list page opens as an empty grid page until the list view is built.

API checks of the list settings route, run against the same instance:

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/108/pages/234/list
{"listSettings":{"columns":[2,1],"sort":[{"columnId":2,"mode":"DESC"}],"quickFilters":[2]}}
owner    200 {"listSettings":{"columns":[2,1],"sort":[{"columnId":2,"mode":"DESC"}],"quickFilters":[2],"opensDetail":true}, ...}
owner    400 {"message":"The columns of the list name a column the page does not show."}   (columns [99])
stranger 404
reader   403 "User reader cannot manage context 108"   (the reader still reads the page: GET 200)

DELETE /index.php/apps/tables/api/1/columns/2   then GET the page:
{"listSettings":{"columns":[1],"sort":[],"quickFilters":[],"opensDetail":true}}
```
