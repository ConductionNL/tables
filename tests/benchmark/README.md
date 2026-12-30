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

The grouped count and the sum need the `api/2/tables/{id}/aggregate` endpoint of `proto/3431-stat-widgets`; on a branch without it the script skips them. On `proto/integration` that endpoint takes `groupBy` (one or two fields, and a date `bucket`), so a grouped count is one request; the round 2 figure below was measured before that and is eight counts, one per option. Opening an application needs the menu routes of `proto/3444-group-visibility`; on a branch without them the script skips it. Each run creates a new application, so delete the old ones when you run often.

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

## Round 1, 27 December 2026: the search index

The same set-up on PostgreSQL 16, `proto/base` with this branch at e07f6e4, a freshly seeded table. The read cases ran once with the table unindexed (the seed's state), then `occ tables:search:reindex` built the index and every case ran again. Median in ms.

| Case | Unindexed | Indexed | Target |
|---|---|---|---|
| page | 180 | 199 | 500 |
| count | 109 | 103 | 300 |
| page-unfiltered | 90 | 82 | |
| filter-selection | 95 | 98 | |
| search, `charlie` (matches 94,736 rows) | 1,668 | 203 | |
| search, `4242` (matches a handful) | 1,521 | 78 | |
| create | 60 | 62 to 74 | |
| update | 58 | 61 to 69 | |
| import of 10,000 rows | about 150 s in round 0 | 236 s, once | |

Building the index for 100,000 rows took 163 s in one `occ` run and wrote 11.75 million index rows (about 117 per row, 1.8 GB with its indexes). The import of 10,000 rows added 1.46 million more. The indexed search and the cell scan returned the same total and the same first rows.

The search case of round 0 (3,089 ms) and the unindexed search here (1,668 ms) differ on what should be the same stack; the cell scan is sensitive to what PostgreSQL holds in memory, so compare search rounds only within one run.

## Round 2, 27 December 2026: the aggregate endpoint

The same PostgreSQL stack with the app at `proto/3431-stat-widgets` (dd02583), the indexed table of round 1, which by now holds 110,035 rows after the import. Median in ms.

| Case | Median | Target |
|---|---|---|
| grouped-count (8 counts) | 769 | 1,000 |
| sum (834 rows) | 403 | |

A single count is 88 ms warm and about 840 ms on the first call after a restart. The sum reads the rows it adds up: it refuses more than 10,000 of them (400, "A sum reads at most 10000 rows; narrow the filter."), so a sum under the round's text filter alone (16,668 rows) cannot be asked, and 834 rows already take 403 ms. Its value comes back as a float with rounding noise (416517.879999999).

## Round 3, 27 December 2026: opening an application

The same stack with the app at `proto/3444-group-visibility` (cf313a3, three migrations applied with `occ upgrade`), the table of round 2 with 110,042 rows. The case counts the API requests a client needs before the first page can draw, not the browser's rendering of it, and the pages hold no widgets yet.

| Case | Median | Target |
|---|---|---|
| open-application (4 requests) | 245 | 1,000 |

The other read cases stayed where they were (page 212, count 112, search 139). A page with data widgets adds one rows request per widget, so ten widgets over this table would be about 1 s on their own.

## Paged tables and the write side, 30 December 2026

A table is read one page at a time from the server once it has more rows than `rowsPagingThreshold` (default 2,000, set by the admin, 0 turns paging off). Every case above runs on a table far over that threshold, so the filtered and sorted page case is the paged read. A filter on a selection column has to name the id of an option on that path (`filter[22][is-equal]=5`); the table sends the id of the option whose label was chosen. A table at or below the threshold loads every row and filters in the browser.

The write side (create, update, import) is recorded in round 0 on PostgreSQL only. Its figures before and after an index change on MariaDB have not been measured: run `rows-api.py` with `--dialect mysql` against a table seeded to 100,000 rows before and after the index change and add the two columns here.
