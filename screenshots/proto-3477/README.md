# List page table with typed cells and relation cells

Taken on a Nextcloud 35 sandbox, signed in as the owner, on the index page "Orders" of an application "Sales".
The Orders table has a text, a number (two decimals), a date, a selection and a relation column; the relation
points at a Customers table and is labelled by its Name column.

- `list-page-cells-1280.png`: 1280 px wide. Each cell renders by its column type: `1,234.50`, `Mar 5, 2026`,
  the selection label `Done`, and the related customer's name.
- `list-page-cells-360.png`: 360 px wide. The table stacks each row as a card with its column titles; the page
  does not scroll sideways (document width 360).

Before the library stylesheet was imported on the index page, the table had no padding or borders and the last
column was cut off at 360 px.
