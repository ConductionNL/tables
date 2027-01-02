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
| grouped-count | one `aggregate` count per option of a selection column (8 requests, one after the other), summed | 1 s |
| open-application | an application over the table with 10 grid pages and 10 menu items (made by the script); the application, its menu, the first page and 50 rows, one request after the other, summed | 1 s |
| sum | `aggregate=sum` of a number column under a selection and a text filter (about 830 rows) | |

The grouped count and the sum need the `api/2/tables/{id}/aggregate` endpoint, and opening an application needs the application menu routes; on a version without them the script skips those cases. Each run creates a new application and seven rows (two warm-up rounds and five timed ones of the create case), so the table grows a little with every round; delete the old applications when you run often.

The results of each round are posted on the issue that asked for the benchmark, not kept in this file.

## Paged tables

A table is read one page at a time from the server once it has more rows than `rowsPagingThreshold` (default 2,000, set by the admin, 0 turns paging off). Every case above runs on a table far over that threshold, so the filtered and sorted page case is the paged read. A filter on a selection column has to name the id of an option on that path (`filter[22][is-equal]=5`); the table sends the id of the option whose label was chosen. A table at or below the threshold loads every row and filters in the browser.
