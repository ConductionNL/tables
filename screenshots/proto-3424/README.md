# Proof for #3424: benchmark the rows API on a table of 100k rows

This issue delivers a benchmark script, not a feature, so its proof is the measurements, not screenshots.

- The script is `tests/benchmark/rows-api.py`; how to seed and run it is in `tests/benchmark/README.md`.
- The measured rounds are recorded in that README, each with the stack, the commit it ran against and the figure per case:
  - Round 0: every case of the issue on PostgreSQL 16 and on MariaDB 10.11.
  - Round 1: search with and without the search index.
  - Round 2: the grouped count and the filtered sum through the aggregate endpoint of #3431.
  - Round 3: opening an application with ten pages, on the branch of #3444.
- Each round was a live run on Nextcloud 35 behind PHP-FPM and nginx, warm, median of five requests. The figures are kept in one place, in `tests/benchmark/README.md`, rather than copied here.

The script seeds only PostgreSQL and MariaDB (`--dialect pgsql|mysql`), because it writes the 100,000 rows with the database client in one transaction. A SQLite instance, like the one the other prototypes were recorded on, cannot run it; the issue does not ask for SQLite, since SQLite is not a production database for Nextcloud.
