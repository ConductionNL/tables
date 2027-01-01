# Index page of an application (prototype of nextcloud/tables#3469, slice 1)

Taken on the sandbox stack (Nextcloud 35.0.4) with the table "live idx" (60 rows, one text column), an application holding it, and an index page "All rows" bound to it with a page size of 25.

- `index-page-1280.png`: 1280 px wide. The page is a tab next to Home and lists the first rows; the position reads "Page 1 of 3".
- `index-page-360.png`: 360 px wide, the same page on a phone.

What the API answered while taking them (rows listing, `limit=25`, `shape=object`): `results` 25, `total` 60, `page` 1, `pages` 3.

A reader with a read share on the table gets page 2 of the same listing (25 of 60 rows) and a 403 when they try to create a row; an unknown user gets 401.

The column header shows the column key (`column_1`) and not its title: the object shape of the listing keys cells by column key, so the page needs the column titles to label it.
