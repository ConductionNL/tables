# Proof for #3427: link widgets

Recorded on 29 December 2026 in Chromium against Nextcloud 35 with this branch (`proto/3427-link-widgets`, head of the branch before this commit) installed from source and built with `npm run build`, on SQLite. The instance had run later prototype branches before, so `appinfo/info.xml` was set to the installed version locally; that change is not committed.

The page "Overview" of the application "Project desk" holds three link widgets, saved through `PATCH /ocs/v2.php/apps/tables/api/2/contexts/1/pages/7`:

1. "Back to the dashboard": kind `page`, target `dashboard`, variant primary.
2. "Open all projects": kind `table`, target 1, variant secondary.
3. "Nextcloud documentation": kind `url`, target `https://docs.nextcloud.com`, variant tertiary.

| File | What it shows |
| --- | --- |
| `link-widgets-1280.png` | the page at 1280 px, signed in as the owner: the three widgets side by side, each one `NcButton` in its own variant |
| `link-widgets-360.png` | the same page at 360 px: the widgets stack in one column and every button stays readable |

Checked through the API while setting this up:

- A link to a page the application does not have (`no-such-page`) is refused when the page is saved: 400, "Widget setting link.link has no valid page target." So the "shows nothing when the page is not in the application" case only happens when a page is deleted after the widget was saved.

What the screenshots show that does not work well:

- The tertiary variant has no button outline, so on its widget card the "Nextcloud documentation" link reads as plain text, not as something to click. Nothing tells the reader that it opens a new tab either.
- At 360 px the page header wraps: "Edit page" moves below the title, and "Add page" sits at the edge of the tab bar.
