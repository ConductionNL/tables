# Cases on the default status are counted and shown (ConductionNL/.github#1394)

Taken on 30 December 2026 on Nextcloud 35 with the case-management example imported from its template. Its cases are created without a stored status when the status is the default (Open).

| File | What it shows |
| --- | --- |
| `home-open-count-1280.png`, `home-open-count-360.png` | Home counts 6 open cases (status is not Closed): the 4 on Open, most of them on the default, and the 2 In progress. Before the fix it said 3. |
| `detail-default-status-1280.png`, `detail-default-status-360.png` | The Case page of a case with no stored status shows Status Open, as the list does. Before the fix it showed "–". |
