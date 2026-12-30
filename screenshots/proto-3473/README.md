# Stages widget screenshots

Taken on a Nextcloud 35 sandbox with the "Permits" table: a text column "Case" and a selection column "Stage" with the options Received, In review and Decided, and five rows. The page "Stages" of the application "Permits desk" holds one stages widget on that table, with the column setting on "Stage".

- `stages-1280.png`: 1280 px wide. Each option of the column is one box, in the order of the options, with its row count and the case of each row.
- `stages-360.png`: 360 px wide. The boxes wrap under each other. The widget keeps its height on the grid and scrolls inside itself, so the third box starts below the fold.
- `stages-360-scrolled.png`: the same page with the widget scrolled to its end. Every stage and every row can be reached; nothing is cut off.

# Week strip widget screenshots

Taken on a Nextcloud 35 sandbox on Wednesday 30 December 2026 with the "Visits" table: a text column "Visit" and a date-only column "When", and six rows, five in this week and one the week after. The page "This week" of the application "Permits desk" holds one week strip widget on that table, with the date column on "When", the title column on "Visit" and five days.

- `week-strip-1280.png`: 1280 px wide. Monday to Friday each get one box with the visits of that day. Today has a coloured border. Visits on days that are already over say "past", and Thursday says "Nothing planned". The visit of next week is not shown.
- `week-strip-360.png`: 360 px wide. The days wrap two to a row and the widget scrolls inside its box, like the stages widget.

A save of the widget without a date column is refused with 400 "Widget setting weekStrip.dateColumn is required."

# Timeline widget screenshots

Taken on a Nextcloud 35 sandbox on Wednesday 30 December 2026 with the "Projects" table: a text column "Project" and two date-only columns "Start" and "End", and six rows. "Training new staff" has no end date. The page "Planning" of the application "Permits desk" holds one timeline widget on that table, with the start column on "Start", the end column on "End" and the title column on "Project".

- `timeline-1280.png`: 1280 px wide. Six weeks from Monday 21 December, one week back and five ahead. Each row is a bar from its start to its end, sorted by start. The line marks today. "Year-end report" ended before today and is grey. "Permit portal redesign" started before the range, so its bar has a square left end; "Budget 2027 review" runs past it, so its bar has a square right end. "Training new staff" has no end and fills its start day only.
- `timeline-1280-later.png`: the same page after "Later": the next six weeks, where only "Budget 2027 review" still runs.
- `timeline-360.png`: 360 px wide, scrolled inside the widget. The title and dates of each row sit above its bar, and every second week label is left out so the scale stays readable.

A save of the widget without a start column is refused with 400 "Widget setting timeline.startColumn is required."
