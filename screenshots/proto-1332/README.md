# proto/base: Robert's aggregation answers on a table with rows

ConductionNL/.github#1332, acceptance criterion "Aggregation is on proto/base": the aggregate route answers for a table with rows. The route is API only, so this folder holds the requests and responses instead of screenshots.

Checked on 30 December 2026 against `proto/base` at b7b96486 (fork #90 to #92 merged through #153), on a throwaway Nextcloud 35 with the app enabled at 3.0.0-dev.9 and a scoped vendor built with php-scoper.

## Setup

1. `POST /ocs/v2.php/apps/tables/api/2/tables` with `{"title":"Orders","template":"custom"}`: table 1.
2. `POST /api/2/columns/number` (Amount, `column_1`) and `POST /api/2/columns/text` (Region, `column_2`) on table 1.
3. `POST /api/2/tables/1/rows` four times: 10 North, 25 North, 7 South, 40 West.
4. `POST /api/2/contexts` with `{"name":"Sales","slug":"sales","nodes":[{"id":1,"type":0,"permissions":1}]}`: application `sales`, table node `table_1`.

## Totals over the table

`POST /ocs/v2.php/apps/tables/api/2/apps/sales/graphql`

```graphql
{ table_1 { value { count sum(column: column_1) avg(column: column_1) min(column: column_1) max(column: column_1) } } }
```

```json
{"data":{"table_1":{"value":{"count":4,"sum":82,"avg":20.5,"min":7,"max":40}}}}
```

## Grouped by a column

```graphql
{ table_1 { grouped(by: column_2) { key count sum(column: column_1) } } }
```

```json
{"data":{"table_1":{"grouped":[{"key":"North","count":2,"sum":35},{"key":"South","count":1,"sum":7},{"key":"West","count":1,"sum":40}]}}}
```

Both answers match the rows: 10 + 25 + 7 + 40 = 82, and North holds 10 + 25.
