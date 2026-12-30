<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Proof for the JSON Schema fragment of the json column (nextcloud/tables#3420, question 2)

This slice is API only, so this folder holds requests and responses, not screenshots. The screenshots of the json column in the table UI are in `screenshots/proto-3420/` on `proto/3420-json-column`.

Recorded on 30 December 2026 against this branch (e40c812) on a throwaway Nextcloud 35.0.4 with SQLite, served by `php -S`. `admin` owns the table "Orders" (id 1). `bob` has a read-only share of it. The OCS responses are shown as their `ocs.data` part.

### A list as the fragment is refused

```
POST /ocs/v2.php/apps/tables/api/2/columns/json
{"baseNodeId":1,"baseNodeType":"table","title":"Bad","customSettings":{"jsonSchema":[1,2]}}
```

Response:

```
{
 "message": "The JSON Schema of the column is not usable: must be a JSON object"
}
HTTP 400
```

### A remote $ref is refused

```
POST /ocs/v2.php/apps/tables/api/2/columns/json
{"baseNodeId":1,"baseNodeType":"table","title":"Remote","customSettings":{"jsonSchema":{"$ref":"https://example.com/s.json"}}}
```

Response:

```
{
 "message": "The JSON Schema of the column is not usable: Unresolved reference: https://example.com/s.json#"
}
HTTP 400
```

### The owner creates a json column with a usable fragment

```
POST /ocs/v2.php/apps/tables/api/2/columns/json
{"baseNodeId":1,"baseNodeType":"table","title":"Payload","customSettings":{"jsonSchema":{"type":"object","required":["a"],"properties":{"a":{"type":"integer"}}}}}
```

Response:

```
{
 "id": 1,
 "uuid": "01a2c5aa-d9c5-746e-929e-87f4876851b5",
 "tableId": 1,
 "title": "Payload",
 "technicalName": "column_1",
 "createdBy": "admin",
 "createdByDisplayName": "admin",
 "createdAt": "2026-12-30 06:37:18",
 "lastEditBy": "admin",
 "lastEditByDisplayName": "admin",
 "lastEditAt": "2026-12-30 06:37:18",
 "viewColumnInformation": null,
 "type": "json",
 "subtype": "",
 "mandatory": false,
 "description": "",
 "numberDefault": null,
 "numberMin": null,
 "numberMax": null,
 "numberDecimals": null,
 "numberPrefix": "",
 "numberSuffix": "",
 "textDefault": null,
 "textAllowedPattern": null,
 "textMaxLength": null,
 "textUnique": null,
 "selectionOptions": [],
 "selectionDefault": "null",
 "datetimeDefault": null,
 "usergroupDefault": [],
 "usergroupMultipleItems": null,
 "usergroupSelectUsers": null,
 "usergroupSelectGroups": null,
 "usergroupSelectTeams": null,
 "showUserStatus": null,
 "customSettings": {
  "jsonSchema": {
   "type": "object",
   "required": [
    "a"
   ],
   "properties": {
    "a": {
     "type": "integer"
    }
   }
  }
 }
}
HTTP 200
```

### A matching cell is stored

```
POST /ocs/v2.php/apps/tables/api/2/tables/1/rows
{"data":{"1":{"a":1}}}
```

Response:

```
{
 "id": 1,
 "uuid": "01a2c5aa-db5b-70ac-ab6a-b4b8c6e0c129",
 "tableId": 1,
 "createdBy": null,
 "createdAt": null,
 "lastEditBy": null,
 "lastEditAt": null,
 "data": [
  {
   "columnId": 1,
   "value": {
    "a": 1
   }
  }
 ],
 "dataByAlias": {
  "column_1": {
   "columnId": 1,
   "value": {
    "a": 1
   }
  }
 }
}
HTTP 200
```

### A cell without the required property is refused

```
POST /ocs/v2.php/apps/tables/api/2/tables/1/rows
{"data":{"1":{"b":1}}}
```

Response:

```
{
 "message": "Column \"Payload\" does not match its JSON Schema: /: The required properties (a) are missing"
}
HTTP 400
```

### A cell with the wrong type is refused

```
POST /ocs/v2.php/apps/tables/api/2/tables/1/rows
{"data":{"1":{"a":"one"}}}
```

Response:

```
{
 "message": "Column \"Payload\" does not match its JSON Schema: /a: The data (string) must match the type: integer"
}
HTTP 400
```

### The api/1 row update is checked the same way

```
PUT /index.php/apps/tables/api/1/rows/1
{"data":{"1":{"a":"one"}}}
```

Response:

```
{
 "message": "Column \"Payload\" does not match its JSON Schema: /a: The data (string) must match the type: integer"
}
HTTP 400
```

### No empty row was left by the refused creates

```
GET /index.php/apps/tables/api/1/tables/1/rows
```

Response:

```
[
 {
  "id": 1,
  "uuid": "01a2c5aa-db5b-70ac-ab6a-b4b8c6e0c129",
  "tableId": 1,
  "createdBy": "admin",
  "createdAt": "2026-12-30 06:37:18",
  "lastEditBy": "admin",
  "lastEditAt": "2026-12-30 06:37:18",
  "data": [
   {
    "columnId": 1,
    "value": "{\"a\":1}"
   }
  ],
  "dataByAlias": {
   "column_1": {
    "columnId": 1,
    "value": "{\"a\":1}"
   }
  }
 }
]
HTTP 200
```

### A reader with a read-only share cannot add a json column

```
POST /ocs/v2.php/apps/tables/api/2/columns/json
{"baseNodeId":1,"baseNodeType":"table","title":"Reader","customSettings":{"jsonSchema":{"type":"object","required":["a"],"properties":{"a":{"type":"integer"}}}}}
```

Response:

```
[]
HTTP 403
```

