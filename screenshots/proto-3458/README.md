# Screenshots: application file (prototype of nextcloud/tables#3458)

Taken in Chromium against a Nextcloud 35.0.4 sandbox, signed in as admin, at 1280 px and 360 px width.

| File | What it shows |
| --- | --- |
| `import-dialog-templates-1280.png`, `import-dialog-templates-360.png` | "Import an application" opened from the Applications caption menu, before a file is chosen. The lower part lists the three example applications that ship with Tables (asset management, case management, meeting actions), each with a Create button. |
| `import-dialog-preview-1280.png`, `import-dialog-preview-360.png` | The same dialog after choosing `case.tablesapp`, an application file downloaded with "Download application file". The preview lists the tables it creates with their row counts and the number of pages, before anything is imported. The Import button runs the import. |

The application file itself, as downloaded (`application-3.tablesapp`, served as `application/vnd.nextcloud.tables.app+zip`):

```
application.json
tables/case-types.json
tables/cases.json
pages.json
rows/case-types.json
rows/cases.json
```
