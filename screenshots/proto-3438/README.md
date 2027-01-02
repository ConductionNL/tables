<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Proof for nextcloud/tables#3438: submit a form page without an account

Taken in Chromium on Nextcloud 35 (SQLite) by a logged-out visitor who opened a form page's share link (`/index.php/apps/tables/s/{token}`). The owner made the table, the application and the form page with one mandatory text column, then shared the page.

| File | What it shows |
| --- | --- |
| `form-1280.png` | The shared form at 1280 px: the page's own title ("Sign up") above the step heading ("You"), the one field the form lists (Name, marked mandatory) and Submit. No table, rows, users or other columns are shown. |
| `form-360.png` | The same form at 360 px: the field spans the width and Submit stays on screen, with no sideways scroll. |

The submit results, the 400 answers for a missing mandatory field and for a column the form does not list, the 404 on the public rows route, and the link list and delete are covered by the six tests in `playwright/e2e/public-form.spec.ts`. They are not shown as images.
