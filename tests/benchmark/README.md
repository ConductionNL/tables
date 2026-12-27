# Rows API benchmark

`rows-api.py` builds a table of 100,000 rows and 30 columns (12 text, 10 number, 4 selection, 4 date) and times the `api/2` rows listing against it: warm, median of five rounds, in ms. It is a script for developers, run by hand per round; timings on shared CI runners vary too much to compare rounds.

```bash
# once: create the table through the API, write the rows with the database client
python3 tests/benchmark/rows-api.py seed --base http://127.0.0.1:8080 --password-file app-password.txt \
    --sql-command "psql -q -v ON_ERROR_STOP=1 -h 127.0.0.1 -U nextcloud nextcloud"
# MariaDB: --dialect mysql --sql-command "mariadb nextcloud"

# each round: the read cases, a single create and update, and a CSV import of 10k rows
python3 tests/benchmark/rows-api.py run --base http://127.0.0.1:8080 --password-file app-password.txt \
    --table <id printed by seed> --import-rows 10000 --json round.json
```

Sign in with an app password: a login password adds the password hash check to every request. The import adds its rows to the table, so run it last or seed a new table for the next round. The seeded rows bypass the search index, so the table is left unindexed and a search reads the cells.

To time the search with the index, build it once after the seed and run the read cases again:

```bash
sudo -u www-data php occ tables:search:reindex <id printed by seed>
```

The command marks the table indexed, so from then on the search case reads the index instead of the cells. Do not write rows by SQL into a table that is marked indexed: a search would not find them until the next rebuild.

## Cases

| Case | Request | Target |
|---|---|---|
| page | text filter `contains`, sorted descending on a number column, 50 rows | 500 ms |
| count | the same filter, `limit=1`, read from `total` | 300 ms |
| page-unfiltered | page 1000 of 50 rows | |
| filter-selection | one selection option, 50 rows | |
| search | one word; without the search index after the seed, with it after `tables:search:reindex` | |
| create, update | one row through `api/2` | before and after an index change |
| import | CSV of 10,000 rows through `api/1/import/table` | before and after an index change |

The grouped count on a selection column (target 1 s) and opening an application with 10 menu items (target 1 s to the first page) are not cases yet: the rows API has no grouped count, and the second needs a seeded application.

## Round 0, 27 December 2026

Nextcloud 35.0.4 on PostgreSQL 16 and on MariaDB 10.11, each with APCu and PHP-FPM 8.4 (20 workers) behind nginx, Xdebug off, `proto/base` at f8116c6. Median in ms; the filter matched 16,668 of 100,000 rows on both.

| Case | PostgreSQL 16 | MariaDB 10.11 | Target |
|---|---|---|---|
| page | 153 | 620 | 500 |
| count | 105 | 241 | 300 |
| page-unfiltered | 91 | 49 | |
| filter-selection | 110 | 235 | |
| search | 3,089 | 1,161 | |
| create | 56 | 29 | |
| update | 53 | 29 | |
| import of 10,000 rows | about 150 s, once | 106 s, once | |

On MariaDB the filtered, sorted page is over its target.
