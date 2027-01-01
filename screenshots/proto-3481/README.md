# Row actions in the object table widget: edit and quick edit

Taken on a local Nextcloud 35 as the owner of the table, with a list widget whose settings name `Status` as its quick edit column.

- `list-1280.png`, `list-360.png`: the list with an Edit and a Quick edit action per row. At 360 px the action column pushes the table wider than the screen, so the Title column scrolls sideways.
- `quick-edit-1280.png`, `quick-edit-360.png`: quick edit opens a dialog with only the configured column; Save writes the row through `PUT /api/2/tables/{id}/rows/{rowId}`. At 360 px the dialog fills the screen.

A reader of the table gets no Edit action, and quick edit opens read-only without Save (Playwright `context-object-table-edit.spec.ts`).
