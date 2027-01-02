# Integration screenshots: case management and asset management

Taken on 30 December 2026 from `proto/integration` on Nextcloud 35 (SQLite), with Chromium at 1280 px and 360 px wide. Every name has a `-1280.png` and a `-360.png` file. Both applications were created from the shipped templates (`POST /api/2/application-templates/{slug}`), the same files that are exported under `examples/`.

What was added by hand after the import, because a template cannot carry it:

- the handler (admin) and the department (the groups Complaints and Permits) on every case;
- a PDF on the first two cases, and a photo and a warranty PDF on every asset (generated demo files in the admin's Files);
- the link share of the "Report a case" page, with public forms switched on (`public_forms_enabled`);
- a share of the case application with the group Permits, and a user Pieter Jansen in that group (`case-department-view` comes from a later import of the same template, with the view).

## Case management

| Need | File | What it shows |
| --- | --- | --- |
| Dashboard of open cases | `case-home` | The Home page: header, the open-case count (cases whose status is not Closed) and the case list. The count reads 6: the four cases on Open, most of them stored on the column default, and the two In progress. Retaken after ConductionNL/.github#1394 was merged in, on a fresh import, so the handler and department columns are still empty here. |
| Stages | `case-home-chart` | Lower on Home: cases per status (Open, In progress, Closed) as a pie drawn in plain SVG. |
| Case list | `case-list` | The cases table with handler, deadline, status, documents, department and case type. |
| Search | `case-search` | The same list after typing "permit" into the search field: only the four permit requests remain. Filters are the table's own view filters; no saved filter is shown here. |
| Case detail with documents and parties | `case-detail` | The Case page of one case: its fields, the attached `complaint-letter.pdf` and the department. Parties is empty here, because the instance had no Contacts app when these were taken. |
| Parties | `case-detail-parties` | The Case page of a case whose Parties holds Maria de Groot, a contact in the admin's address book (Contacts app installed, contact added over CardDAV, its UID put in the cell). The page shows her name; the 360 px shot is scrolled inside the card to the field. |
| Case type with its cases | `case-type` | The Case type page with every case of that type (related rows). |
| Internal intake form | `case-form` | The "New case" form in three steps (the case, who handles it, documents), for signed-in staff. |
| Public intake form | `case-public-form`, `case-public-form-sent` | "Report a case" opened by its link with no session: two steps (what happened, how we reach you), then the confirmation after submitting. The submitted report arrives as a row in Cases. The form holds no user, group or relation column, because a visitor cannot pick those. |
| Access by department | `case-department-member`, `case-department-view` | Pieter Jansen, a member of the group Permits, opens the application shared with that group: he reads the cases but has no "Create row" button. "My department's cases" is a view the template ships, filtered on Department contains @me, which matches every group of whoever opens it: Pieter sees only the four permit cases, sorted by deadline, and admin (in neither group) sees none. The application share still lets Pieter open the whole Cases table; restricting a department to its own rows would mean sharing the view instead of the table. |

## Asset management

| Need | File | What it shows |
| --- | --- | --- |
| Cards with a photo | `asset-home` | The Home page: header, total value of all assets, and a card per asset with its photo. |
| Value per category | `asset-home-chart` | Lower on Home: value per category as bars, and the locations as points (no tile server is set, so the map says so). |
| Documents per asset | `asset-detail` | The Asset page of one asset, naming its photo and its warranty PDF. |
| Quick capture form | `asset-form` | The "New asset" form in three steps (the asset, where it is, photo and documents). |
| Location with its assets | `location-detail` | The Location page with the assets at that location. |

## What is still prototype or faked

- The photos and documents are generated demo files, not part of the template.
- Department access: the view narrows what a department sees, but the application share still reaches the whole table (see above).
- Parties needs the Contacts app on the instance; the template cannot bring contacts, so they are added by hand.
