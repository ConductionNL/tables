<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Proof for nextcloud/tables#3443: settings and user preferences of an application

This prototype is API only (the settings page that renders them is #3449), so this folder holds requests and responses, not screenshots.

Recorded on 30 December 2026 against this branch (14bcc77) on a throwaway Nextcloud 35.0.4 with SQLite, served by `php -S`. `admin` owns the application "Customer desk" (id 1). `bob` has a share of the application. `carol` has no access. The OCS responses are shown as their `ocs.data` part.

One thing the record shows: an empty preferences object comes back as `[]`, not `{}` (the owner's read below). The insight note asks for a criterion that requires `{}`, because typed clients expect an object.

### The owner declares the settings schema

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/schema
{"schema":{"type":"object","required":["currency"],"properties":{"currency":{"type":"string","enum":["EUR","USD"]},"vatRate":{"type":"number"}}}}
```

Response:

```
{
 "contextId": 1,
 "schema": {
  "type": "object",
  "required": [
   "currency"
  ],
  "properties": {
   "currency": {
    "type": "string",
    "enum": [
     "EUR",
     "USD"
    ]
   },
   "vatRate": {
    "type": "number"
   }
  }
 },
 "values": []
}
HTTP 200
```

### Values that match are stored

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/values
{"values":{"currency":"EUR","vatRate":21}}
```

Response:

```
{
 "contextId": 1,
 "schema": {
  "type": "object",
  "required": [
   "currency"
  ],
  "properties": {
   "currency": {
    "type": "string",
    "enum": [
     "EUR",
     "USD"
    ]
   },
   "vatRate": {
    "type": "number"
   }
  }
 },
 "values": {
  "currency": "EUR",
  "vatRate": 21
 }
}
HTTP 200
```

### A value outside the enum is refused

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/values
{"values":{"currency":"GBP"}}
```

Response:

```
{
 "message": "Setting currency must be one of the allowed values"
}
HTTP 400
```

### An undeclared setting is refused

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/values
{"values":{"currency":"EUR","colour":"red"}}
```

Response:

```
{
 "message": "Setting colour is not declared in the schema of the application"
}
HTTP 400
```

### A missing required setting is refused

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/values
{"values":{"vatRate":9}}
```

Response:

```
{
 "message": "Setting currency is required"
}
HTTP 400
```

### A reader of the application reads the settings

```
GET /ocs/v2.php/apps/tables/api/2/contexts/1/settings
```

Response:

```
{
 "contextId": 1,
 "schema": {
  "type": "object",
  "required": [
   "currency"
  ],
  "properties": {
   "currency": {
    "type": "string",
    "enum": [
     "EUR",
     "USD"
    ]
   },
   "vatRate": {
    "type": "number"
   }
  }
 },
 "values": {
  "currency": "EUR",
  "vatRate": 21
 }
}
HTTP 200
```

### A reader cannot change them

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/settings/values
{"values":{"currency":"USD"}}
```

Response:

```
[]
HTTP 403
```

### A user without access gets 404

```
GET /ocs/v2.php/apps/tables/api/2/contexts/1/settings
```

Response:

```


HTTP 404
```

### A reader keeps preferences of their own

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/preferences
{"preferences":{"startPage":"orders","compact":true}}
```

Response:

```
{
 "contextId": 1,
 "preferences": {
  "startPage": "orders",
  "compact": true
 }
}
HTTP 200
```

### The owner does not see the reader's preferences

```
GET /ocs/v2.php/apps/tables/api/2/contexts/1/preferences
```

Response:

```
{
 "contextId": 1,
 "preferences": []
}
HTTP 200
```

### A list as preferences is refused

```
PUT /ocs/v2.php/apps/tables/api/2/contexts/1/preferences
{"preferences":[1,2]}
```

Response:

```
{
 "message": "Preferences must be an object of named values"
}
HTTP 400
```

