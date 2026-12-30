<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Proof for nextcloud/tables#3444: limit menu items, pages and widgets to groups

This prototype is API only (the editor is #3453), so this folder holds requests and responses, not screenshots. It follows acceptance path 6 of `playwright/e2e/visibility.spec.ts`.

Recorded on 30 December 2026 against this branch (cf313a3) on a throwaway Nextcloud 35.0.4 with SQLite, served by `php -S`. `admin` owns the application "Visibility" (id 2) with the grid page "Intake" (id 3, slug `intake`), two text widgets on it ("For everyone", and "For the group" with id 4) and the menu link "Group link" (id 3). `bob` is in the group `sales`, `carol` is not; both have the application shared with read permission. Each call sends its own Basic credentials with no session cookie. The OCS responses are shown as their `ocs.data` part.

### The owner limits the menu item to the group sales

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/menu/3/groups
{"groups":["sales"]}
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "parentId": null,
 "title": "Group link",
 "displayTitle": "Group link",
 "icon": null,
 "description": null,
 "target": {
  "url": "https://nextcloud.com"
 },
 "groups": [
  "sales"
 ]
}
HTTP 200
```

### The owner limits the second widget of the page

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3/widgets/4/groups
{"groups":["sales"]}
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "pageType": "grid",
 "slug": "intake",
 "title": "Intake",
 "icon": null,
 "description": null,
 "version": 1,
 "widgets": [
  {
   "id": 3,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 0,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For everyone"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": null
  },
  {
   "id": 4,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 2,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For the group"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": [
    "sales"
   ]
  }
 ],
 "groups": null
}
HTTP 200
```

### The owner limits the page

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3/groups
{"groups":["sales"]}
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "pageType": "grid",
 "slug": "intake",
 "title": "Intake",
 "icon": null,
 "description": null,
 "version": 1,
 "widgets": [
  {
   "id": 3,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 0,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For everyone"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": null
  },
  {
   "id": 4,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 2,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For the group"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": [
    "sales"
   ]
  }
 ],
 "groups": [
  "sales"
 ]
}
HTTP 200
```

### An unknown group is refused

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3/groups
{"groups":["no-such-group"]}
```

Response:

```
{
 "message": "Group no-such-group does not exist"
}
HTTP 400
```

### carol, a member outside the group, cannot change the groups

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3/groups
{"groups":[]}
```

Response:

```
[]
HTTP 403
```

### bob, in the group, sees the menu item, without its groups

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/menu
```

Response:

```
[
 {
  "id": 2,
  "contextId": 2,
  "parentId": null,
  "title": null,
  "displayTitle": "Visibility",
  "icon": null,
  "description": null,
  "target": {
   "pageId": 2
  }
 },
 {
  "id": 3,
  "contextId": 2,
  "parentId": null,
  "title": "Group link",
  "displayTitle": "Group link",
  "icon": null,
  "description": null,
  "target": {
   "url": "https://nextcloud.com"
  }
 }
]
HTTP 200
```

### bob opens the page with both widgets

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "pageType": "grid",
 "slug": "intake",
 "title": "Intake",
 "icon": null,
 "description": null,
 "version": 1,
 "widgets": [
  {
   "id": 3,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 0,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For everyone"
   },
   "source": null,
   "parentId": null,
   "parentTab": null
  },
  {
   "id": 4,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 2,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For the group"
   },
   "source": null,
   "parentId": null,
   "parentTab": null
  }
 ]
}
HTTP 200
```

### carol's menu leaves the item out

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/menu
```

Response:

```
[
 {
  "id": 2,
  "contextId": 2,
  "parentId": null,
  "title": null,
  "displayTitle": "Visibility",
  "icon": null,
  "description": null,
  "target": {
   "pageId": 2
  }
 }
]
HTTP 200
```

### carol gets 404 on the page by id

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3
```

Response:

```
{
 "message": "A not found error occurred. More details can be found in the logs. Please reach out to your administration."
}
HTTP 404
```

### carol gets 404 on the page by slug

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/pages/intake
```

Response:

```
{
 "message": "A not found error occurred. More details can be found in the logs. Please reach out to your administration."
}
HTTP 404
```

### The owner opens the page to everyone again

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3/groups
{"groups":[]}
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "pageType": "grid",
 "slug": "intake",
 "title": "Intake",
 "icon": null,
 "description": null,
 "version": 1,
 "widgets": [
  {
   "id": 3,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 0,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For everyone"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": null
  },
  {
   "id": 4,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 2,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For the group"
   },
   "source": null,
   "parentId": null,
   "parentTab": null,
   "groups": [
    "sales"
   ]
  }
 ],
 "groups": null
}
HTTP 200
```

### carol now opens the page, without the group's widget

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/pages/3
```

Response:

```
{
 "id": 3,
 "contextId": 2,
 "pageType": "grid",
 "slug": "intake",
 "title": "Intake",
 "icon": null,
 "description": null,
 "version": 1,
 "widgets": [
  {
   "id": 3,
   "type": "text",
   "title": null,
   "icon": null,
   "description": null,
   "gridX": 0,
   "gridY": 0,
   "gridWidth": 4,
   "gridHeight": 2,
   "settings": {
    "text": "For everyone"
   },
   "source": null,
   "parentId": null,
   "parentTab": null
  }
 ]
}
HTTP 200
```

### The owner's menu shows the item with its groups

```
GET /ocs/v2.php/apps/tables/api/2/contexts/2/menu
```

Response:

```
[
 {
  "id": 2,
  "contextId": 2,
  "parentId": null,
  "title": null,
  "displayTitle": "Visibility",
  "icon": null,
  "description": null,
  "target": {
   "pageId": 2
  },
  "groups": null
 },
 {
  "id": 3,
  "contextId": 2,
  "parentId": null,
  "title": "Group link",
  "displayTitle": "Group link",
  "icon": null,
  "description": null,
  "target": {
   "url": "https://nextcloud.com"
  },
  "groups": [
   "sales"
  ]
 }
]
HTTP 200
```

