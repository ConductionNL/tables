
## Map page

`map-owner-1280.png`, `map-owner-360.png`: the owner (a manager) opens a map page. Above the map sit the editor for the source table or view and the columns that hold the places; below it the map draws the rows as markers.
`map-reader-1280.png`, `map-reader-360.png`: a member with read-only access to the application sees the same page without the editor. The two markers are the rows of the Places table. No tile server is set in this sandbox, so the markers show on a plain background and the page says so.

Live API check (Nextcloud 35, SQLite), owner `admin`, reader `mapreader` with read-only access:
- POST a map page without config: 200, config `{nodeRelId: null, map: []}`.
- POST with a source and the latitude, longitude and title columns: 200, the map settings come back with their defaults filled in.
- POST with a source and no columns: 400 `Widget setting map.latitudeField is required.`; a source that is not a node of the application: 400; links config on a map page: 400.
- The reader reads the page: 200; the reader POSTs or PATCHes: 403.
- The owner PATCHes the config with the page version: 200; files config on a map page: 400.
