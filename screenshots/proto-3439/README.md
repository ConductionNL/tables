# Proof for #3439: audit trail of row changes with a read endpoint

This issue has no frontend change, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3439-row-audit-trail`, head d187b8f) installed from source, on SQLite.

## Setup

- Table 1, "Customer projects", owned by `admin`. `editor` may update its rows.
- View 1, "Task list", shows only the columns "Task name" (1) and "Progress" (4). `viewer` has a read-only share of that view and no share of the table. `outsider` has no access.
- Three changes to row 6, after the branch was installed:
  1. `admin` renamed the task (column 1).
  2. `editor` changed the budget (column 7, hidden in the view).
  3. `editor` changed the progress (column 4) and the budget (column 7) in one save.

All requests send `OCS-APIRequest: true` and `Accept: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`.

## Requests and responses

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `GET tables/1/rows/6/audit` | `admin` | 200 | three entries, newest first, each with user, time and old and new value per column |
| 02 | `GET views/1/rows/6/audit` | `viewer` | 200 | two entries: the rename and the progress change; the budget-only update is left out, and entry 3 shows only column 4 |
| 03 | `GET tables/1/rows/6/audit` | `viewer` | 404 | `viewer` may not read the table |
| 04 | `GET tables/1/rows/6/audit` | `outsider` | 404 | |
| 05 | `GET tables/1/rows/6/audit?page=2&limit=1` | `admin` | 200 | one entry (id 2), `total: 3`, `pages: 3` |
| 06 | `GET tables/1/rows/6/audit?limit=0` | `admin` | 400 | empty body, no file |
| 07 | `DELETE tables/1/rows/6` | `admin` | 200 | the row is deleted |
| 08 | `GET tables/1/rows/6/audit` | `admin` | 200 | four entries; the newest is `action: delete` |
| 09 | `GET views/1/rows/6/audit` | `viewer` | 404 | the trail of a deleted row is not readable through a view |

## What this shows

- Every save writes an entry with who, when, and the old and new value of each changed cell.
- A reader through a view sees only that view's columns, and an update that touched only hidden columns is left out.
- Paging works, and a limit of 0 is refused.
- The trail of a deleted row stays readable for whoever may read the table.

## What it shows that does not work yet

- The delete entry (08, entry 4) has `changes: []`. The values the row had when it was deleted are not kept, so the trail cannot say what was deleted; that only follows from replaying the earlier entries, which is impossible for a row created before the trail existed (row 6 has no create entry). The issue should say whether a delete entry carries the last values.
- Changes name columns by id (`columnId: 7`). A client has to fetch the columns to show a title, and after a column is deleted its entries name a column that no longer exists. The issue should say whether entries carry the column title or technical name too.
- The 400 for `limit=0` (06) has no body, so a client gets no reason.
