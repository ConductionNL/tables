<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Journey tests of the app builder

Both use cases (the case management and asset management examples) and their journeys are walked twice: through `api/2` with Newman, and in the browser with Playwright. [COVERAGE.md](COVERAGE.md) lists every journey, its steps, and which Newman folder and Playwright spec cover it.

A step that a known defect still breaks asserts the correct behaviour and is marked as an expected failure with the number of its defect story. It turns into an ordinary passing test once the fix lands. Steps marked `new` fail on a defect that has no story yet.

## Newman (api/2)

The collection signs in with app passwords, one per role, which you pass in through the environment. Nothing with a credential is stored in the repository.

```bash
# app passwords for admin (builder), robert (user), reader (reader) and remko (outsider)
eval "$(tests/postman/app-passwords.sh <nextcloud-container>)"
export TABLES_BASE_URL=http://localhost:8080
export TABLES_USER_GROUP=casework   # a group the user is in and the reader is not
npm run test:newman
```

The accounts can be changed with `TABLES_<ROLE>_USER`; the defaults are in `tests/postman/tables-app-builder.postman_environment.json`. The run goes through the collection once per use case in `tests/postman/use-cases.json`, makes every name unique per run and deletes what it made at the end, so it can be repeated on the same instance. It prints the totals: passed, failed, and expected failures per story.

The workflow `.github/workflows/newman.yml` runs it on every pull request, on Nextcloud 35 with PostgreSQL, with accounts and app passwords made inside the job.

The collection is generated: change a journey in `tests/postman/build-collection.mjs` and run `node tests/postman/build-collection.mjs`.

## Playwright (browser)

```bash
BASE_URL=http://localhost:8080/index.php/ npm run test:e2e:journeys
```

Without `BASE_URL` Playwright starts its own test server, as for the other specs. On an instance of your own, switch the first run wizard off (`occ app:disable firstrunwizard`), since its dialog covers the page, and give Playwright something on its ready port so it does not start a server (`PLAYWRIGHT_READY_PORT`, see `playwright.config.ts`). The journey specs also run in `playwright.yml` with the rest of the suite.

The journey specs `playwright/e2e/journey-*.spec.ts` make their own accounts and group with the admin account (`admin`/`admin`, or `NC_USER` and `NC_PASS`), and walk each use case as builder, as user and as reader, at 1280 and at 360 pixels wide.
