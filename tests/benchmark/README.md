# Rows API benchmark

`rows-api.py` builds a table of 100,000 rows and 30 columns (12 text, 10 number, 4 selection, 4 date) and times the `api/2` rows listing against it: warm, median of five rounds, in ms. It is a script for developers, run by hand per round; timings on shared CI runners vary too much to compare rounds.

```bash
# once: create the table through the API, write the rows with the database client
python3 tests/benchmark/rows-api.py seed --base http://127.0.0.1:8080 --password-file app-password.txt \
    --sql-command "psql -q -v ON_ERROR_STOP=1 -h 127.0.0.1 -U nextcloud nextcloud"
# MariaDB: --dialect mysql --sql-command "mysql nextcloud"

# each round: the read cases, a single create and update, and a CSV import of 10k rows
python3 tests/benchmark/rows-api.py run --base http://127.0.0.1:8080 --password-file app-password.txt \
    --table <id printed by seed> --import-rows 10000 --json round.json
```

Sign in with an app password: a login password adds the password hash check to every request. The import adds its rows to the table, so run it last or seed a new table for the next round. The seeded rows bypass the search index, so the table is left unindexed and a search reads the cells.

## Cases

| Case | Request | Target |
|---|---|---|
| page | text filter `contains`, sorted descending on a number column, 50 rows | 500 ms |
| count | the same filter, `limit=1`, read from `total` | 300 ms |
| page-unfiltered | page 1000 of 50 rows | |
| filter-selection | one selection option, 50 rows | |
| search | one word, table without the search index | |
| create, update | one row through `api/2` | before and after an index change |
| import | CSV of 10,000 rows through `api/1/import/table` | before and after an index change |

The grouped count on a selection column (target 1 s) and opening an application with 10 menu items (target 1 s to the first page) are not cases yet: the rows API has no grouped count, and the second needs a seeded application.

## Round 0, 27 December 2026

Nextcloud 35.0.4, PostgreSQL 16, APCu, PHP-FPM 8.4 (20 workers) behind nginx, Xdebug off, `proto/base` at f8116c6.

| Case | Median |
|---|---|
| page | 153 ms |
| count | 105 ms |
| page-unfiltered | 91 ms |
| filter-selection | 110 ms |
| search | 3,089 ms |
| create | 56 ms |
| update | 53 ms |
| import of 10,000 rows | about 150 s, once |

MariaDB not run yet.
