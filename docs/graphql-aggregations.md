<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Aggregations over GraphQL

Dashboards and filter menus need counts, sums and distinct values without loading every row. Each application (context) has a GraphQL endpoint for that. It only reads; rows are written through the REST routes of `api/2`.

```
POST /ocs/v2.php/apps/tables/api/2/apps/{application}/graphql
OCS-APIRequest: true
Content-Type: application/json

{"query": "...", "variables": {...}, "operationName": null}
```

`{application}` is the slug of the application. Authentication and CSRF work as on the other `api/2` routes, so a browser session sends `OCS-APIRequest: true`. The response is a plain GraphQL response, `{"data": ..., "errors": [...]}`, without the OCS envelope. A query that fails or is refused still answers 200 with `errors`, each with a `message` and, for a field that failed, a `path`. An aggregation that fails, for example on a filter the listing refuses, is null with its error in `errors`; the other aggregations of the query still return their data. The status is 400 without a query, with variables that are no JSON object, or when the slug matches applications of several owners, and 404 when the user cannot access an application with the slug. The endpoint allows 60 requests per user per minute.

## Schema

The schema is built per request from the tables and views of the application that the user can read, so introspection only shows those. A table or view the user cannot read is absent: a query on it is refused as an unknown field. Federated tables and views are left out.

- `application { name slug }` names the application.
- Each table or view is a field named after its slug in the application (`open_orders`). A table or view without a slug, or with the slug `application`, is called `table_{id}` or `view_{id}`.
- Columns are enum values named after their technical name, or `column_{id}` for a column without one, whose name is no valid GraphQL name, or whose name is the `column_{id}` of another column. Which columns a field accepts is part of the schema: `sum` and `avg` only take number columns, `min` and `max` number and date and time columns.
- A view aggregates the rows inside the view, with the columns it shows; its filter always applies.

Every table or view field has these aggregations:

| Field | Returns |
|---|---|
| `value(filter, search)` | the aggregates of all rows the filter and search select |
| `grouped(by, filter, search, orderBy, limit)` | the aggregates per value of a selection, usergroup, text line, number, date and time, relation or array column |
| `timeseries(column, interval, timezone, from, to, filter, search)` | the aggregates per day, ISO week (from Monday), month or year of a date or date and time column, or of `createdAt` or `updatedAt` |
| `distinct(column, filter, search, orderBy, limit)` | the values of a column with the number of rows that hold them |

The aggregate fields of `value`, of each group and of each period are:

- `count`: the number of rows; `count(column: x)` the number of rows with a value in x;
- `sum(column: x)` and `avg(column: x)` of a number column, null without values;
- `min(column: x)` and `max(column: x)` of a number column (a number) or a date and time column (the text it stores, such as `2026-03-01 10:30`).

Use aliases to ask for several of them: `{ open: count(column: status) total: sum(column: amount) }`. All aggregate fields of an aggregation are computed in one SQL query.

A group has `key` (the value as the column stores it: an option id, a user, group or team id, the row id of a target row, a text, a number or a date), `label` (the label of a selection option, or the name of a user, group or team) and `type` (`user`, `group` or `team` for a usergroup column). Rows without a value are in the group with key `null`, which comes last. `orderBy` is `COUNT_DESC` (the default), `COUNT_ASC`, `VALUE_ASC` or `VALUE_DESC`; selection options sort by value in the order of the options. `limit` defaults to 100, at most 1000.

**Columns with several values per row.** On a usergroup column, an array column, a relation with several targets or a selection of several options, a row counts in the group of each value it holds. The groups together can therefore hold more rows than the table has, and their counts and sums add up to more than the total.

**Rows without a value.** A row without a cell in a column, which happens when the column was added after the row, has the column's default, as the filter of the rows listing reads it: this applies to text lines, selections (also checkboxes and selections of several options) and numbers, in every aggregation. Such a row is in the group of the default, and the default counts in `count`, `sum`, `avg`, `min` and `max`. An empty cell stays empty. The defaults of dates and times (such as today) and of usergroups are not applied, as the filter does not compare them as values either; without a default the row is in the group null.

`distinct` leaves out the rows without a value; its `count` is the number of rows under the filter that hold the value.

## Filters

`filter` takes the filter of the rows listing (`GET /api/2/{tables|views}/{id}/rows`) as one value: `{field: value}` or `{field: {operator: value}}`, all of which must match. Fields, operators and values are those of the listing, and are checked by the same code, so a widget and the list next to it show the same rows. Since a name with a dash cannot be written in a GraphQL object literal, operators can also be written in camel case (`isGreaterThan` for `is-greater-than`). Numbers and booleans are compared as the text they stand for. Pass the filter as a variable to use the names of the listing as they are. `search` searches as the listing does.

## Periods

`timeseries` counts the periods in the timezone of the user (the Nextcloud setting, else the instance's `default_timezone`), or in `timezone`, an IANA name such as `Europe/Amsterdam`. Date and time cells are read in the instance timezone, as everywhere in Tables; dates are calendar days and are not converted; `createdAt` and `updatedAt` are moments, converted to the timezone. Each period has `start` and `end` (the first day after it), as `YYYY-MM-DD`. The periods run from the period of `from` (else the first period with rows) to the period of `to` (else the last period with rows), including the periods without rows. `from` and `to` are `YYYY-MM-DD` and inclusive; rows outside them are left out. Without rows the timeseries is empty, unless both `from` and `to` are given: then it has all their periods, with a count of 0. Rows without a value are left out.

A timeseries has at most 1000 periods. It also reads at most 50,000 distinct days, hours or minutes from the database (per hour when the timezone is not the one the times are stored in, per minute for a timezone that is not a whole number of hours from UTC); a timeseries with more is refused with an error: choose a shorter range or a longer interval.

## Limits

A query is refused, with an error and without running anything, when it

- has more than 2000 fields, counting a fragment each time it is spread; this is checked first, so a query of fragments that multiply, or of a fragment spread inside itself, is refused before it is expanded,
- is more than 15 levels deep,
- has a complexity above 1000 (every field counts 1, every aggregation 20 more),
- asks for more than 10 aggregations (`value`, `grouped`, `timeseries`, `distinct`), or
- asks for more than 50 aggregate fields; a fragment counts each time it is spread.

Introspection is allowed.

## Examples

```graphql
query Dashboard($open: TablesFilter) {
  orders {
    open: value(filter: $open) {
      count
      total: sum(column: amount)
      average: avg(column: amount)
    }
    perStatus: grouped(by: status) {
      key
      label
      count
      sum(column: amount)
    }
    perMonth: timeseries(column: ordered, interval: MONTH, from: "2026-01-01", to: "2026-12-31") {
      start
      count
    }
    customers: distinct(column: customer, orderBy: VALUE_ASC, limit: 50) {
      value
      count
    }
  }
}
```

with the variables `{"open": {"status": "1", "amount": {"is-greater-than": "100"}}}`. The answer:

```json
{
  "data": {
    "orders": {
      "open": {"count": 12, "total": 4310.5, "average": 359.21},
      "perStatus": [
        {"key": "1", "label": "Open", "count": 12, "sum": 4310.5},
        {"key": "2", "label": "Closed", "count": 30, "sum": 9120},
        {"key": null, "label": null, "count": 2, "sum": null}
      ],
      "perMonth": [{"start": "2026-01-01", "count": 7}, {"start": "2026-02-01", "count": 0}],
      "customers": [{"value": "Acme", "count": 4}]
    }
  }
}
```
