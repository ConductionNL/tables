# Proof for #3440: advisory locks on rows

This issue has no frontend change, so this folder holds requests and responses instead of screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3440-row-locks`, head 645b29a) installed from source, on SQLite.

## Setup

- Table 1, "Customer projects", owned by `admin`.
- `editor` has a share of table 1 with read, create, update and delete. `reader` has a read-only share. `outsider` has no access.
- Row 6 ("Intranet move") is the row under test; row 4 is used for the delete.

All requests send `OCS-APIRequest: true`, `Accept: application/json` and, with a body, `Content-Type: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`. A save sends `{"data": [{"columnId": 7, "value": ...}]}` (column 7 is "Budget"). Each response is in the file named after its number.

## Requests and responses

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `POST tables/1/rows/6/lock` `{"seconds": 120}` | `admin` | 200 | the lock: row 6, holder `admin`, `expiresAt` |
| 02 | `GET tables/1/rows/6` | `editor` | 200 | `lock` with holder and expiry in the cells shape |
| 03 | `GET tables/1/rows/6?shape=object` | `editor` | 200 | `@self.lockedBy: admin`, `@self.lockedUntil` |
| 04 | `PUT tables/1/rows/6` | `editor` | 423 | "The row is locked by admin." with the lock |
| 05, 06, 07 | take, extend, release the lock | `editor` | 423 | "The row is locked by admin." |
| 08, 09, 10 | take, extend, release the lock | `reader` | 403 | refused before the service runs |
| 11 | `POST tables/1/rows/6/lock` | `outsider` | 404 | empty body |
| 12a, 12 | take the lock again, then save | `admin` | 200, 200 | the holder saves through its own lock |
| 12b | `PUT tables/1/rows/6` | `editor` | 423 | still locked by `admin` |
| 13 | `PUT tables/1/rows/6/lock` `{"seconds": 600}` | `admin` | 200 | a later `expiresAt` |
| 14, 14b | `DELETE tables/1/rows/6/lock` | `admin` | 200 | released |
| 15 | `PUT tables/1/rows/6` | `editor` | 200 | saves once the row is free |
| 16, 16b | `POST tables/1/rows/6/lock` `{"seconds": 2}` | `editor` | 200 | a short lock |
| 17 | `PUT tables/1/rows/6`, four seconds later | `admin` | 200 | the expired lock no longer blocks |
| 17b | `GET tables/1/rows/6` | `admin` | 200 | `lock: null` |
| 18, 19 | `editor` takes a lock; `admin` releases it | `editor`, `admin` | 200, 200 | the table owner breaks another user's lock |
| 20, 21 | `editor` locks row 4; `admin` deletes row 4 | `editor`, `admin` | 200, 200 | the delete is not refused |
| 22 | `GET tables/1/rows/4` | `admin` | 404 | the row is gone, and its lock with it |
| 23 | `PUT tables/1/rows/6` with `{"data": {"7": 5000}}` | `admin` | 500 | see below |

## What this shows

- Take, extend and release work on `api/2`, and a lock expires after the time asked for.
- A save, take, extend or release by another user answers 423 and names the holder.
- Both read shapes say whether the row is locked and by whom.
- A reader gets 403 on all three lock routes; someone without access gets 404.
- The table owner can break a lock; a deleted row leaves no lock behind.

## What it shows that does not work yet

- A user with update rights deletes a row someone else has locked (20 to 22). The issue only names saves; the insight note recommends refusing a delete with 423 as well.
- A save whose `data` is an object keyed by column id (23) answers 500 ("Column with id 0 is not part of table with id 1" in the log) instead of 400. This is not part of the lock change, but every client that tries the lock flow by hand runs into it: the lock check passes and the malformed body then fails as a server error.
