# Screenshots of the list page prototype

Taken by `playwright/e2e/context-list-page.spec.ts` on Nextcloud 35.

- `add-list-page-1280.png`: the "Add page" dialog at 1280 px with "List of rows" chosen, a table picked in "Table or view" and the title filled in.
- `add-list-page-360.png`: the same dialog at 360 px; the three page types wrap and every field stays in the width.

- `list-page-1280.png`: the new list page open, with its tab in the page bar and the row of its table under the page title.
- `list-page-360.png`: the same at 360 px. The pager row of the data widget is wider than the screen and clips at the left; that is the existing data widget's layout, also on grid pages.

The list does not apply its own columns, sort and quick filters yet: it shows the table or view as it is.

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

- `configure-list-1280.png` / `configure-list-360.png`: "Configure the list" from the page's action menu, with "Name" picked under "Sort by" and "Descending" just chosen. The shot catches the order buttons mid colour transition, so both look half selected; the spec checks the radio is checked and that the saved settings say `DESC`.
- `quick-filter-1280.png` / `quick-filter-360.png`: a list page whose settings name "Name" as a quick filter, with two rows ("Printer is jammed", "Toner is empty"). The quick filter row sits under the page title; "toner" is typed in it and only "Toner is empty" is left. The typed text is never saved: the spec reads the page back and its `quickFilters` is still just the column id. The quick filter also shows as a "Contains" chip under the column name, like a filter set from the column menu.
- `sort-rules-1280.png` / `sort-rules-360.png`: "Configure the list" on a page saved through the API with two sort rules, Status descending, then Name ascending. The dialog shows both rules; the second has a remove button. "Add a sort rule" is gone because the table has only two columns and both are used. The spec then removes the second rule, adds it again (only Name is offered) and saves; both rules come back from the API.
