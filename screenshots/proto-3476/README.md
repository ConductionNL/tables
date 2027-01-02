# Screenshots of the application shell (nextcloud/tables#3476)

Taken with Chromium on Nextcloud 35, application "Projects CRM" opened at its own address `/apps/tables/app/1`. Its menu: the start page, "Clients", and a group "Reports" with "Yearly" and "Monthly".

| File | What it shows |
| --- | --- |
| `shell-1280.png` | 1280 px, owner: the application's own navigation with the start page as "Home", the menu in its order with one level of nesting, and "Edit application" at the bottom. |
| `shell-1280-yearly.png` | 1280 px, owner, after clicking "Clients" in the menu: the page opens and its menu entry and page tab are active. |
| `shell-1280-reader.png` | 1280 px, a user with the application shared read-only: the same menu, no "Edit application". |
| `edit-application-1280.png` | 1280 px, owner, after Enter on the focused "Edit application" entry: the application's edit dialog opens on top of the page. |
| `shell-360-closed.png` | 360 px: the navigation starts collapsed, as `NcAppNavigation` does on a narrow screen. |
| `shell-360.png` | 360 px with the navigation opened by its toggle: nothing cut off, the page does not scroll sideways (scrollWidth 360). |

The "Could not fetch tables" toasts come from scoped vendor classes this sandbox cannot build; they are not part of the shell.

## Admin section

| File | What it shows |
| --- | --- |
| `admin-section-1280.png` | Administration settings, "Additional settings", 1280 px: the "Tables applications" section lists Calendar, Contacts, Deck, Maps and Talk, none enabled on this instance, each with "Install and enable" (to the server's app management, filtered on the app). A non-admin user gets 403 on this page. |
| `admin-section-360.png` | The same section at 360 px: nothing cut off, scrollWidth 360. |
| `count-badge-1280.png` | The owner of "Projects CRM" at 1280 px. The menu item "All clients" leads to the table Clients and shows its 4 rows as a counter. |
| `count-badge-360.png` | The same at 360 px with the navigation opened; the counter stays next to the item. |

## Features and roadmap page

The application "Product plans" with a page of type `roadmap` (created with `POST api/2/applications/{id}/roadmap-pages`) behind the menu item "Roadmap".

| File | What it shows |
| --- | --- |
| `roadmap-page-1280.png` | The page at 1280 px: two features, then the roadmap grouped as In progress, Planned and Done. |
| `roadmap-sidebar-1280.png` | The same after choosing "Charts": the entry is marked and the sidebar on the right shows its status and description. |
| `roadmap-page-360.png` | The page at 360 px with the navigation closed: the entries take the full width, scrollWidth 360. |
| `roadmap-sidebar-360.png` | The sidebar at 360 px, covering the page as Nextcloud's sidebar does on a phone, with its close button. |
