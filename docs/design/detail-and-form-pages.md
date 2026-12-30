<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Detail page and form page of an application

A design proposal for discussion before the code (#3434). It covers two page
types: a **detail page** that shows one row with its related data, and a **form
page** that creates a row from a table's columns. The implementation follows in
#3435 (detail page), #3436 (its sidebar), #3437 (form page) and #3438 (public
submit).

The sketches are static HTML in `docs/design/mockups/` (open them in a browser,
resize to phone width). Screenshots at 1280 px and 360 px are in
`screenshots/proto-3434/`. The numbered black dots in the sketches show the
keyboard order. The sketches only approximate Nextcloud's look; the pages are
built from `@nextcloud/vue` components and the server's CSS variables.

## How a user moves through an application

```mermaid
flowchart LR
    L[list or data widget] --> D["detail page: header, widget grid"]
    D --> SB["sidebar: Files, Relations, Linked, Activity"]
    L --> N[action: New]
    N --> F[form page, one or more steps]
    F --> V{valid?}
    V -- no --> F
    V -- yes --> C[confirmation]
    C --> D
```

A row opens as a page, not a modal. A change to a row happens in place on the
detail page. The form page is only for creating, so there is no switch between
a view mode and an edit mode.

## Detail page

Address: `/apps/tables/application/<applicationId>/row/<rowId>`. The router
already has this route (`src/router.js`), today it opens the row modal. The row
id is enough inside one instance (agreed on #3093), so this address can become
the row's reference URL.

![Detail page, desktop](../../screenshots/proto-3434/detail-1280.png)

| Part | What it shows | Component |
| --- | --- | --- |
| Header bar | Back to the list, the row title (the table's title column), its status, actions | `NcButton`, `NcChip`, `NcActions` |
| Widget grid | The same grid as an application page (`GridPage`), with widgets bound to this row: fields, a related list, a next step | existing grid, Tables' copies of `NcTable`, `NcPagination`, `NcStatsBlock` |
| Field widget | Label and value per column; a value turns into its input on click or Enter | `NcTextField`, `NcSelect`, `NcDateTimePicker`, `NcCheckboxRadioSwitch` |
| Sidebar | Files, Relations, Linked, Activity | `NcAppSidebar` with one `NcAppSidebarTab` each |
| Tabs on the page | Only when the designer puts tabs in the grid | Tables' copy of `NcTabs` (nextcloud-libraries/nextcloud-vue#9143) |

### Actions and where they sit

| Action | Where | Who sees it |
| --- | --- | --- |
| Back to the list | first button of the header | everyone |
| Change a value | on the value itself; Enter or the checkmark saves, Escape cancels | readers with update rights; others see plain text |
| Share | header | users who may share the table or application |
| Delete, Copy link, Open in table | the `⋯` menu in the header | delete only with delete rights |
| Open or close the sidebar | last button of the header | everyone |
| Add a file, add a relation, add a link | at the top of their sidebar tab | readers with update rights |

Following jancborchardt's points on #3099: Nextcloud's own words (Share,
Delete, Copy link), a checkmark to save instead of a floppy icon, edit borders
in `var(--color-border)` (the primary colour only on the value being edited),
and the row title shown once in the sidebar header and not again inside a tab
or widget.

### Sidebar

`NcAppSidebar`, as in Files and Deck, with four tabs:

- **Files**: files attached to the row's file columns and the row's folder.
- **Relations**: rows of other tables that point to this row, or that it points to.
- **Linked**: mails, Deck cards, files and rows of other tables linked through #3468. A link whose other end the reader cannot open shows the captured summary only, without a URL (see the mail in the sketch).
- **Activity**: the row's activity stream, as the row modal shows today.

Audit trail and lock state are #3448, the sidebar configuration in the designer is #3455.

### Phone width

![Detail page, phone](../../screenshots/proto-3434/detail-360.png)

At 360 px the grid becomes one column in grid order, labels go above values and
the header actions wrap below the title. The sidebar is not shown next to the
page: `NcAppSidebar` opens over the page when the sidebar button is pressed (the
sketch shows its content below the page to keep it in one picture). Nothing is
cut off and the page does not scroll sideways (checked in Chromium at 360 px:
0 px horizontal overflow).

### Keyboard order

Back (1), Share (2), More actions (3), Sidebar (4), then the widgets in grid
order, inside each widget its values from top to bottom (5) and its buttons
(6), then the sidebar tab list (7), which moves with the arrow keys. Focus is
always visible as the server's focus ring. Saving a value keeps focus on that
value; Escape returns focus to it unchanged.

## Form page

Address: `/apps/tables/application/<applicationId>/page/<pageId>`, a page of
type `form` bound to one table. The form shows the table's columns that the
page configuration selects, in its order.

![Form page with steps, desktop](../../screenshots/proto-3434/form-1280.png)

- **One step**: the fields and one Create button, no stepper.
- **Several steps**: `NcStepper` (nextcloud-libraries/nextcloud-vue#9162) above the fields; Back and Next at the bottom right, Create on the last step. A step can be reopened from the stepper once it is valid.
- **Validation**: on Next or Create, not while typing. A summary at the top (`NcNoteCard` type error, `role="alert"`) says how many fields need attention; each field shows its own message below it (`NcTextField` `error` and `helper-text`). Focus moves to the first field with an error.
- **Confirmation**: `NcEmptyContent` with a checkmark, the created row's title, and two buttons: Open the case (opens the detail page) and Create another. A public form (#3438) only offers Create another, since the submitter cannot open the row.

![Confirmation](../../screenshots/proto-3434/confirm-1280.png)

Keyboard order: the fields top to bottom (1 to 4), then Back (5) and Next or
Create (6). Enter in a single-line field moves to the next step only from the
last field. At 360 px the fields take the full width and the buttons stay at
the bottom right; no horizontal scroll (`screenshots/proto-3434/form-360.png`).

## Questions for maintainers

1. **Where do files, relations and activity sit?** (a) `NcAppSidebar` tabs, like Files and Deck, or (b) tabs on the page. The sketch takes (a): users of Nextcloud look there. (b) would be cheap to build too (the `NcTabs` copy exists for page tabs), but it puts row metadata in the grid that the designer then has to place on every detail page.
2. **How does a user change a row on the detail page?** (a) in place, field by field, or (b) through the form page. The sketch takes (a) for changes and the form page for creating. (b) means a second page type for editing and the jump between view and edit mode that #3099 asks to avoid.
3. **New: what happens with the row modal?** (a) the modal stays for tables and views, the detail page is for applications only, or (b) the detail page replaces the modal everywhere. We would go with (a) for now: tables and views have no grid to lay out a detail page, and replacing the modal is a separate decision.
4. **New: which column is the title?** The header and sidebar need one. (a) the first text column, (b) a column marked as title in the table settings. We would go with (b) with (a) as the fallback, since #3468's captured summaries need the same choice.

## Where the build differs from this note

The prototypes of #3435, #3436 and #3437 were compared with this note on
30 December 2026. Each difference stays open until it is built as this note
says, or decided here.

| Part | This note | Built | Open question |
|---|---|---|---|
| Address of a row | `/application/<id>/row/<rowId>` | `/application/<id>/page/<pageId>/row/<rowId>` | Keep the page id, so one table can have a detail page per application, or drop it, since there is one detail page per table |
| Changing a row | In place, field by field | The fields widget is read only; changes go through the row dialog | Question 2 above |
| Header | Back, status chip, Share, more menu, sidebar toggle | Breadcrumbs with Activity, Sidebar (the tab editor) and Lock | Which of the note's actions to add, and where the lock sits |
| Sidebar tabs | Files, Relations, Linked, Activity | Files, Related rows, Activity | Whether Linked (#3468) gets a tab of its own or joins Related rows |
| Steps of a form | `NcStepper` | A list of the steps above the fields | Copy `NcStepper` from nextcloud-libraries/nextcloud-vue#9162, as `NcCard` and `NcTable` are copied |
| Errors on a form | A summary at the top and a message per field | A message per field, checked before Next and Submit, also for the range of a number | Whether to add the summary |
| Confirmation | Open the case, Create another | The confirmation text and Fill in again, or the new row opens when the page says so | Whether to offer both buttons |
