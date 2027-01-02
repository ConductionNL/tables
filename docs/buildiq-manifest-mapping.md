<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Importing a buildiq application package

`POST /api/2/manifest/preview` and `POST /api/2/manifest/import` take `source=buildiq` with a
buildiq application package as `manifest`. The package is mapped onto a Tables application
manifest first and then imported like any manifest. The response adds `dropped`: every part of
the package Tables left out or changed, with its path and the reason.

The preview and import of an existing application (`POST /api/2/applications/{id}/manifest/preview`
and `.../import`) take `source=buildiq` too, behind the same check as any import into an application:
the person must manage it.

## Importing a package again

An import as a new application looks for the application an earlier import of the same package
made for the person, matched exactly by the package's application slug. When there is one, the
package updates that application instead of making a second one: what the package adds is
created, what it changes is changed, and nothing is deleted. The answer says `updated: true` and
names the application under `context`; the preview then shows that update.

## The package

| Key | Holds |
|---|---|
| `app` | the application's identity: `slug`, `name`, `description` |
| `manifest` | the application's pages and menu (the buildiq app manifest) |
| `schemas` | one JSON Schema per object type, by schema name |

Any other top-level key is dropped.

## Application

| buildiq | Tables |
|---|---|
| `app.name` | application name |
| `app.slug` | application slug (from the name when absent), in the stored form: lowercase, words joined by `_`. A name that gives no slug, such as one without Latin letters or only digits, gives `imported_` and a code made from the name, never the slug of an application made without one |
| `app.description` | application description |
| `app.icon` | the application icon when Tables has an icon by that name; otherwise `star`, listed in `dropped` |

## Schemas and properties

A schema becomes a table owned by the importing person, titled by the schema's `title` (else
its name). A property becomes a column titled by its `title` (else its name), mandatory when the
schema lists it under `required`. The columns keep the order of the schema's properties. A
column's technical name is the property name in lowercase with its words joined by `_`, so
`decisionDate` becomes `decision_date`. A title or name that is not a text, or is empty, falls
back to the name of the schema or property; a title over 200 bytes or a description over 2000
characters is cut. Each of these is listed in `dropped`.

| Property | Column |
|---|---|
| `string` | text, line; `maxLength` becomes the maximum length, and over 255 the long subtype; a `maxLength` that is not a whole number above zero is listed in `dropped` |
| `string` with `enum` | selection with those options |
| `string`, format `date-time` / `date` / `time` | datetime, its date or time subtype |
| `string`, format `uri` or `url` | text, link |
| `string`, format `markdown` or `html` | text, rich |
| `string`, format `text` | text, long |
| `string` with another format, such as `email` | text, line; the format is listed in `dropped`, as a manifest cannot carry a column format |
| `number` | number; `minimum` and `maximum` become its bounds |
| `integer` | number with 0 decimals; `minimum` and `maximum` become its bounds |
| `number` or `integer` with `enum` | selection with those options |
| `boolean` | selection, check |
| `array` of `string` with `enum` | selection, multi |
| `$ref` to a schema in the package | relation to that table; its label column is the target's first text column, else its first column |

Any other keyword of a property or schema, such as `pattern`, `minLength`, `default` or an
`x-` extension, and any field of `app` other than its name, slug, icon and description, is
listed in `dropped`.

Dropped, with the reason in `dropped`:

| Property | Why |
|---|---|
| `$ref` to a schema outside the package | the target table would not exist |
| `array` of `$ref` | a relation column holds one target |
| `array` without fixed options | Tables has no list column |
| `object` | Tables has no column for nested objects |
| no `type` | nothing to map it onto |

## Pages and menu

| buildiq | Tables |
|---|---|
| `index` page of a schema in the package | a menu item opening that table, titled after the table, since buildiq menu labels are translation keys |
| `menu` entries | the order of those menu items, by `order` |
| everything else | dropped: `detail`, `dashboard` and `custom` pages, menu entries that open none of the index pages, `dependencies`, `flows`, `setup`, `walkthrough`, `widgets` |

The application keeps the start page every new application gets, first in the menu.

## Not imported

The objects of an OpenRegister register (the data) are not part of a package and are not
imported. There is no export back to a buildiq package.
