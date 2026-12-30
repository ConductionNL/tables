# Tags card screenshots

Taken on a Nextcloud 35 sandbox with the "Projects" table (columns Project, Start and End) in the application "Permits desk". Its detail page "Project" holds two open row widgets: "Fields" and "Tags", the second with its part set to tags. The system tags "urgent" and "Appeal" exist and are public; "urgent" is on the row "Permit portal redesign".

- `tags-card-1280.png`: 1280 px wide, signed in as the owner. The tags card shows "urgent" as a chip with a remove button, and a select "Add a tag" that offers only the tags not on the row yet.
- `tags-card-360.png`: 360 px wide, scrolled to the card. The cards stack; the chip and the select fit without horizontal scroll.

API, owner and a reader with a read-only share of the table:

    PUT    /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tags/1   (owner)  200 [{"id":1,"name":"urgent"}]
    GET    /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tags     (reader) 200 [{"id":1,"name":"urgent"}]
    DELETE /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tags/1   (reader) 403
    PUT    /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tags/1   (reader) 403
    PUT    /ocs/v2.php/apps/tables/api/2/tables/1/rows/999/tags/1 (owner)  404
