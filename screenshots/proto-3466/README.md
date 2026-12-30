# Proof for #3466: `api/2/applications` routes next to the context routes

The routes are API, so this folder holds requests and responses. The frontend change (the store and the scheme dialogs call `api/2/applications`) has no visible difference on screen, so there are no screenshots.

Recorded on 29 December 2026 against Nextcloud 35 with this branch (`proto/3466-application-routes`, head ad2eb66) installed from source, on SQLite. The instance had run later prototype branches before, so `appinfo/info.xml` was raised locally to run this branch's migration; that change is not committed.

## Setup

- Application 1, "Project desk", owned by `admin`. `reader` has a read-only share of it. `outsider` has no access.

All requests send `OCS-APIRequest: true`, `Accept: application/json` and, with a body, `Content-Type: application/json`. Paths are below `/ocs/v2.php/apps/tables/api/2`.

## Requests and responses

| # | Request | User | Status | What the response says |
| --- | --- | --- | --- | --- |
| 01 | `GET contexts` | `admin` | 200 | the applications `admin` can see |
| 02 | `GET applications` | `admin` | 200 | the same data as 01 |
| 03 | `GET contexts/1` | `admin` | 200 | application 1 |
| 04 | `GET applications/1` | `admin` | 200 | the same data as 03 |
| 05 | `GET applications/1` | `reader` | 200 | readable through the share |
| 06 | `GET applications/1` | `outsider` | 404 | |
| 07 | `PUT contexts/1` `{"name": "Hijacked"}` | `reader` | 403 | refused |
| 08 | `PUT applications/1` `{"name": "Hijacked"}` | `reader` | 403 | refused the same way on the new form |
| 09 | `PUT applications/1` with a new description | `admin` | 200 | saved through the new form |
| 12 | `GET /ocs/v2.php/cloud/capabilities` | `admin` | 200 | `tables.features` contains `applications` |

01 and 02, and 03 and 04, were compared after sorting their keys: the data is identical.

## What this shows

- Every `api/2/contexts` route has an `api/2/applications` twin with the same response (01 to 04).
- The new form checks the same permission as the old one: a reader gets 403 on a write through either form, someone without access 404.
- The capabilities tell a client that the application routes exist.

## What it shows that does not work yet

- `openapi.json` on this branch marks none of the context routes deprecated: all 20 `api/2/contexts` operations have `deprecated: false`. The insight note explains why (one controller method serves both routes, and the extractor takes `deprecated` from the method) and leaves the choice to the maintainers.
- The new routes still name their path parameter `{contextId}`, so the OpenAPI document and the generated types say `contextId` on every `applications` path.
