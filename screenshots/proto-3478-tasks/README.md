# Tasks card screenshots

Taken on a Nextcloud 35 sandbox (Tasks app not installed; the tasks are calendar to-dos in a calendar `tasks` that holds VTODO) with the table "Task cases" in the application "Permits desk". Its detail page "Case" holds two open row widgets: "Fields" and "Tasks" (part `tasks`). Row 1 links two tasks by their Tasks-app URLs.

- `tasks-card-1280.png`: signed in as the owner. The late task comes first, "Overdue since January 1, 2020" in bold red, then "Due January 1, 2099".
- `tasks-card-360.png`: the cards stack; the list fits without horizontal scroll.

API, owner and a reader (bob) with a read-only share of the table:

    POST /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/links  url=.../apps/tasks/#/calendars/tasks/tasks/late.ics  (owner)  200
    GET  /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tasks  (owner)  200 two tasks, late one first, overdue true
    GET  /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/tasks  (reader) 200 both tasks with the title kept in the link, due null, url null
    POST /ocs/v2.php/apps/tables/api/2/tables/1/rows/1/links  (reader) 403
    GET  /ocs/v2.php/apps/tables/api/2/tables/1/rows/9999/tasks (owner) 404
    POST links to a task the owner cannot read                        404

The live check found that the calendar manager returns a property as `[value, params]`, not a list of those; the reader and its unit tests assumed the second and listed nothing. Fixed in the same commit.
