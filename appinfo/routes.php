<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		// enable CORS for api calls
		['name' => 'api1#preflighted_cors', 'url' => '/api/1/{path}',
			'verb' => 'OPTIONS', 'requirements' => ['path' => '.+']],
		['name' => 'api2#preflighted_cors', 'url' => '/api/2/{path}',
			'verb' => 'OPTIONS', 'requirements' => ['path' => '.+']],

		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#context', 'url' => '/app/{contextId}', 'verb' => 'GET'],
		['name' => 'PublicSharePage#authenticate', 'url' => '/s/{token}/authenticate', 'verb' => 'POST'],

		['name' => 'tableTemplate#list', 'url' => '/table/templates', 'verb' => 'GET'],

		// API v1
		// -> tables
		['name' => 'api1#index', 'url' => '/api/1/tables', 'verb' => 'GET'],
		['name' => 'api1#createTable',	'url' => '/api/1/tables', 'verb' => 'POST'],
		['name' => 'api1#updateTable',	'url' => '/api/1/tables/{tableId}', 'verb' => 'PUT'],
		['name' => 'api1#getTable',	'url' => '/api/1/tables/{tableId}', 'verb' => 'GET'],
		['name' => 'api1#showScheme',	'url' => '/api/1/tables/{tableId}/scheme', 'verb' => 'GET'],
		['name' => 'api1#deleteTable',	'url' => '/api/1/tables/{tableId}', 'verb' => 'DELETE'],
		// -> views
		['name' => 'api1#indexViews', 'url' => '/api/1/tables/{tableId}/views', 'verb' => 'GET'],
		['name' => 'api1#createView',	'url' => '/api/1/tables/{tableId}/views', 'verb' => 'POST'],
		['name' => 'api1#getView',	'url' => '/api/1/views/{viewId}', 'verb' => 'GET'],
		['name' => 'api1#updateView',	'url' => '/api/1/views/{viewId}', 'verb' => 'PUT'],
		['name' => 'api1#deleteView',	'url' => '/api/1/views/{viewId}', 'verb' => 'DELETE'],
		// -> share
		['name' => 'api1#getShare',	'url' => '/api/1/shares/{shareId}', 'verb' => 'GET'],
		['name' => 'api1#indexViewShares',	'url' => '/api/1/views/{viewId}/shares', 'verb' => 'GET'],
		['name' => 'api1#indexTableShares', 'url' => '/api/1/tables/{tableId}/shares', 'verb' => 'GET'],
		['name' => 'api1#createShare',	'url' => '/api/1/shares', 'verb' => 'POST'],
		['name' => 'api1#deleteShare',	'url' => '/api/1/shares/{shareId}', 'verb' => 'DELETE'],
		['name' => 'api1#updateSharePermissions',	'url' => '/api/1/shares/{shareId}', 'verb' => 'PUT'],
		['name' => 'api1#updateShareDisplayMode',	'url' => '/api/1/shares/{shareId}/display-mode', 'verb' => 'PUT'],
		['name' => 'api1#createTableShare',	'url' => '/api/1/tables/{tableId}/shares', 'verb' => 'POST'],
		// -> columns
		['name' => 'api1#indexTableColumns', 'url' => '/api/1/tables/{tableId}/columns', 'verb' => 'GET'],
		['name' => 'api1#indexViewColumns', 'url' => '/api/1/views/{viewId}/columns', 'verb' => 'GET'],
		['name' => 'api1#createColumn',	'url' => '/api/1/columns', 'verb' => 'POST'],
		['name' => 'api1#createTableColumn', 'url' => '/api/1/tables/{tableId}/columns', 'verb' => 'POST'],
		['name' => 'api1#updateColumn',	'url' => '/api/1/columns/{columnId}', 'verb' => 'PUT'],
		['name' => 'api1#getColumn',	'url' => '/api/1/columns/{columnId}', 'verb' => 'GET'],
		['name' => 'api1#deleteColumn',	'url' => '/api/1/columns/{columnId}', 'verb' => 'DELETE'],
		// -> relations
		['name' => 'api1#indexTableRelations', 'url' => '/api/1/tables/{tableId}/relations', 'verb' => 'GET'],
		['name' => 'api1#indexViewRelations', 'url' => '/api/1/views/{viewId}/relations', 'verb' => 'GET'],
		// -> rows
		['name' => 'api1#indexTableRowsSimple',	'url' => '/api/1/tables/{tableId}/rows/simple', 'verb' => 'GET'],
		['name' => 'api1#indexTableRows',	'url' => '/api/1/tables/{tableId}/rows', 'verb' => 'GET'],
		['name' => 'api1#indexViewRows',	'url' => '/api/1/views/{viewId}/rows', 'verb' => 'GET'],
		['name' => 'api1#createRowInView',	'url' => '/api/1/views/{viewId}/rows', 'verb' => 'POST'],
		['name' => 'api1#createRowInTable', 'url' => '/api/1/tables/{tableId}/rows', 'verb' => 'POST'],

		['name' => 'api1#getRow',	'url' => '/api/1/rows/{rowId}', 'verb' => 'GET'],
		['name' => 'api1#deleteRowByView',	'url' => '/api/1/views/{viewId}/rows/{rowId}', 'verb' => 'DELETE'],
		['name' => 'api1#updateRow',	'url' => '/api/1/rows/{rowId}', 'verb' => 'PUT'],
		['name' => 'api1#deleteRow',	'url' => '/api/1/rows/{rowId}', 'verb' => 'DELETE'],
		// -> import
		['name' => 'api1#importInTable', 'url' => '/api/1/import/table/{tableId}', 'verb' => 'POST'],
		['name' => 'api1#importInView', 'url' => '/api/1/import/views/{viewId}', 'verb' => 'POST'],

		// table
		['name' => 'table#index', 'url' => '/table', 'verb' => 'GET'],
		['name' => 'table#show', 'url' => '/table/{id}', 'verb' => 'GET'],
		['name' => 'table#create', 'url' => '/table', 'verb' => 'POST'],
		['name' => 'table#update', 'url' => '/table/{id}', 'verb' => 'PUT'],
		['name' => 'table#destroy', 'url' => '/table/{id}', 'verb' => 'DELETE'],

		// view
		['name' => 'view#index', 'url' => '/view/table/{tableId}', 'verb' => 'GET'],
		['name' => 'view#indexSharedWithMe', 'url' => '/view', 'verb' => 'GET'],
		['name' => 'view#show', 'url' => '/view/{id}', 'verb' => 'GET'],
		['name' => 'view#create', 'url' => '/view', 'verb' => 'POST'],
		['name' => 'view#update', 'url' => '/view/{id}', 'verb' => 'PUT'],
		['name' => 'view#destroy', 'url' => '/view/{id}', 'verb' => 'DELETE'],

		// rows
		['name' => 'row#index', 'url' => '/row/table/{tableId}', 'verb' => 'GET'],
		['name' => 'row#show', 'url' => '/row/{id}', 'verb' => 'GET'],
		['name' => 'row#indexView', 'url' => '/row/view/{viewId}', 'verb' => 'GET'],
		['name' => 'row#update', 'url' => '/row/{id}/column/{columnId}', 'verb' => 'PUT'],
		['name' => 'row#updateSet', 'url' => '/row/{id}', 'verb' => 'PUT'],
		['name' => 'row#destroyByView', 'url' => '/view/{viewId}/row/{id}', 'verb' => 'DELETE'],
		['name' => 'row#destroy', 'url' => '/row/{id}', 'verb' => 'DELETE'],
		['name' => 'row#presentInView', 'url' => '/view/{viewId}/row/{id}/present', 'verb' => 'GET'],

		// shares
		['name' => 'share#index', 'url' => '/share/table/{tableId}', 'verb' => 'GET'],
		['name' => 'share#indexView', 'url' => '/share/view/{viewId}', 'verb' => 'GET'],
		['name' => 'share#sharePolicy', 'url' => '/share/policy', 'verb' => 'GET'],
		['name' => 'share#show', 'url' => '/share/{id}', 'verb' => 'GET'],
		['name' => 'share#create', 'url' => '/share', 'verb' => 'POST'],
		['name' => 'share#updatePermission', 'url' => '/share/{id}/permission', 'verb' => 'PUT'],
		['name' => 'share#updatePermissions', 'url' => '/share/{id}/permissions', 'verb' => 'PUT'],
		['name' => 'share#updateDisplayMode', 'url' => '/share/{id}/display-mode', 'verb' => 'PUT'],
		['name' => 'share#destroy', 'url' => '/share/{id}', 'verb' => 'DELETE'],

		// import
		['name' => 'import#previewImportTable', 'url' => '/import-preview/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#importV2InTable', 'url' => '/v2/import/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#importV2InView', 'url' => '/v2/import/view/{viewId}', 'verb' => 'POST'],
		['name' => 'import#previewImportView', 'url' => '/import-preview/view/{viewId}', 'verb' => 'POST'],
		['name' => 'import#previewUploadImportTable', 'url' => '/importupload-preview/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#previewUploadImportView', 'url' => '/importupload-preview/view/{viewId}', 'verb' => 'POST'],
		['name' => 'import#importV2UploadInTable', 'url' => '/v2/importupload/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#importV2UploadInView', 'url' => '/v2/importupload/view/{viewId}', 'verb' => 'POST'],
		// deprecated endpoints
		['name' => 'import#importUploadInTable', 'url' => '/importupload/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#importUploadInView', 'url' => '/importupload/view/{viewId}', 'verb' => 'POST'],
		['name' => 'import#importInTable', 'url' => '/import/table/{tableId}', 'verb' => 'POST'],
		['name' => 'import#importInView', 'url' => '/import/view/{viewId}', 'verb' => 'POST'],

		// search
		['name' => 'search#all', 'url' => '/search/all', 'verb' => 'GET'],
	],
	'ocs' => [
		['name' => 'navigation#getAppsNavigation', 'url' => '/navigation', 'verb' => 'GET'],

		// API v2
		['name' => 'ApiGeneral#index', 'url' => '/api/2/init', 'verb' => 'GET'],
		// -> tables
		['name' => 'ApiTables#index', 'url' => '/api/2/tables', 'verb' => 'GET'],
		['name' => 'ApiTables#show', 'url' => '/api/2/tables/{id}', 'verb' => 'GET'],
		['name' => 'ApiTables#showScheme', 'url' => '/api/2/tables/scheme/{id}', 'verb' => 'GET'],
		['name' => 'ApiTables#createFromScheme', 'url' => '/api/2/tables/scheme', 'verb' => 'POST'],
		['name' => 'ApiTables#create', 'url' => '/api/2/tables', 'verb' => 'POST'],
		['name' => 'ApiTables#update', 'url' => '/api/2/tables/{id}', 'verb' => 'PUT'],
		['name' => 'ApiTables#destroy', 'url' => '/api/2/tables/{id}', 'verb' => 'DELETE'],
		['name' => 'ApiTables#transfer', 'url' => '/api/2/tables/{id}/transfer', 'verb' => 'PUT'],
		['name' => 'ApiTables#previewSchemeChanges', 'url' => '/api/2/tables/{id}/scheme/preview-changes', 'verb' => 'POST'],
		['name' => 'ApiTables#importScheme', 'url' => '/api/2/tables/{id}/scheme/import', 'verb' => 'POST'],

		['name' => 'ApiColumns#index', 'url' => '/api/2/columns/{nodeType}/{nodeId}', 'verb' => 'GET'],
		['name' => 'ApiColumns#show', 'url' => '/api/2/columns/{id}', 'verb' => 'GET'],
		['name' => 'ApiColumns#destroy', 'url' => '/api/2/columns/{id}', 'verb' => 'DELETE'],
		['name' => 'ApiColumns#updateNumberColumn', 'url' => '/api/2/columns/number/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateTextColumn', 'url' => '/api/2/columns/text/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateSelectionColumn', 'url' => '/api/2/columns/selection/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateDatetimeColumn', 'url' => '/api/2/columns/datetime/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateUsergroupColumn', 'url' => '/api/2/columns/usergroup/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateTagColumn', 'url' => '/api/2/columns/tag/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateJsonColumn', 'url' => '/api/2/columns/json/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#updateFileColumn', 'url' => '/api/2/columns/file/{id}', 'verb' => 'PUT'],
		['name' => 'ApiColumns#createNumberColumn', 'url' => '/api/2/columns/number', 'verb' => 'POST'],
		['name' => 'ApiColumns#createTextColumn', 'url' => '/api/2/columns/text', 'verb' => 'POST'],
		['name' => 'ApiColumns#createSelectionColumn', 'url' => '/api/2/columns/selection', 'verb' => 'POST'],
		['name' => 'ApiColumns#createDatetimeColumn', 'url' => '/api/2/columns/datetime', 'verb' => 'POST'],
		['name' => 'ApiColumns#createUsergroupColumn', 'url' => '/api/2/columns/usergroup', 'verb' => 'POST'],
		['name' => 'ApiColumns#createTagColumn', 'url' => '/api/2/columns/tag', 'verb' => 'POST'],
		['name' => 'ApiColumns#createJsonColumn', 'url' => '/api/2/columns/json', 'verb' => 'POST'],
		['name' => 'ApiColumns#createFileColumn', 'url' => '/api/2/columns/file', 'verb' => 'POST'],
		['name' => 'ApiColumns#createArrayColumn', 'url' => '/api/2/columns/array', 'verb' => 'POST'],

		['name' => 'ApiFavorite#create', 'url' => '/api/2/favorites/{nodeType}/{nodeId}', 'verb' => 'POST', 'requirements' => ['nodeType' => '(\d+)', 'nodeId' => '(\d+)']],
		['name' => 'ApiFavorite#destroy', 'url' => '/api/2/favorites/{nodeType}/{nodeId}', 'verb' => 'DELETE', 'requirements' => ['nodeType' => '(\d+)', 'nodeId' => '(\d+)']],

		['name' => 'Context#index', 'url' => '/api/2/contexts', 'verb' => 'GET'],
		['name' => 'Context#index', 'url' => '/api/2/applications', 'verb' => 'GET', 'postfix' => 'application'],
		['name' => 'Context#show', 'url' => '/api/2/contexts/{contextId}', 'verb' => 'GET'],
		['name' => 'Context#show', 'url' => '/api/2/applications/{contextId}', 'verb' => 'GET', 'postfix' => 'application'],
		['name' => 'Context#create', 'url' => '/api/2/contexts', 'verb' => 'POST'],
		['name' => 'Context#create', 'url' => '/api/2/applications', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'Context#update', 'url' => '/api/2/contexts/{contextId}', 'verb' => 'PUT'],
		['name' => 'Context#update', 'url' => '/api/2/applications/{contextId}', 'verb' => 'PUT', 'postfix' => 'application'],
		['name' => 'Context#destroy', 'url' => '/api/2/contexts/{contextId}', 'verb' => 'DELETE'],
		['name' => 'Context#destroy', 'url' => '/api/2/applications/{contextId}', 'verb' => 'DELETE', 'postfix' => 'application'],
		['name' => 'Context#exportScheme', 'url' => '/api/2/contexts/{contextId}/scheme/export', 'verb' => 'GET'],
		['name' => 'Manifest#export', 'url' => '/api/2/contexts/{contextId}/manifest', 'verb' => 'GET'],
		['name' => 'Manifest#export', 'url' => '/api/2/applications/{contextId}/manifest', 'verb' => 'GET', 'postfix' => 'application'],
		['name' => 'Manifest#exportArchive', 'url' => '/api/2/contexts/{contextId}/archive', 'verb' => 'GET'],
		['name' => 'Manifest#exportArchive', 'url' => '/api/2/applications/{contextId}/archive', 'verb' => 'GET', 'postfix' => 'application'],
		['name' => 'Manifest#importArchive', 'url' => '/api/2/contexts/{contextId}/archive/import', 'verb' => 'POST'],
		['name' => 'Manifest#importArchive', 'url' => '/api/2/applications/{contextId}/archive/import', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'Manifest#importArchiveNew', 'url' => '/api/2/archive/import', 'verb' => 'POST'],
		['name' => 'Manifest#previewArchiveNew', 'url' => '/api/2/archive/preview', 'verb' => 'POST'],
		['name' => 'ApplicationTemplate#index', 'url' => '/api/2/application-templates', 'verb' => 'GET'],
		['name' => 'ApplicationTemplate#create', 'url' => '/api/2/application-templates/{slug}', 'verb' => 'POST'],
		['name' => 'Manifest#preview', 'url' => '/api/2/contexts/{contextId}/manifest/preview', 'verb' => 'POST'],
		['name' => 'Manifest#preview', 'url' => '/api/2/applications/{contextId}/manifest/preview', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'Manifest#import', 'url' => '/api/2/contexts/{contextId}/manifest/import', 'verb' => 'POST'],
		['name' => 'Manifest#import', 'url' => '/api/2/applications/{contextId}/manifest/import', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'AppTemplate#save', 'url' => '/api/2/contexts/{contextId}/templates', 'verb' => 'POST'],
		['name' => 'AppTemplate#save', 'url' => '/api/2/applications/{contextId}/templates', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'AppTemplate#index', 'url' => '/api/2/templates', 'verb' => 'GET'],
		['name' => 'AppTemplate#destroy', 'url' => '/api/2/templates/{templateId}', 'verb' => 'DELETE'],
		['name' => 'AppTemplate#setInstanceWide', 'url' => '/api/2/templates/{templateId}/instance-wide', 'verb' => 'PUT'],
		['name' => 'AppTemplate#createApplication', 'url' => '/api/2/templates/{templateId}/applications', 'verb' => 'POST'],
		['name' => 'Manifest#previewNew', 'url' => '/api/2/manifest/preview', 'verb' => 'POST'],
		['name' => 'Manifest#importNew', 'url' => '/api/2/manifest/import', 'verb' => 'POST'],
		['name' => 'AppPackage#generate', 'url' => '/api/2/contexts/{contextId}/app-package', 'verb' => 'GET', 'requirements' => ['contextId' => '(\d+)']],
		['name' => 'AppPackage#generate', 'url' => '/api/2/applications/{contextId}/app-package', 'verb' => 'GET', 'requirements' => ['contextId' => '(\d+)'], 'postfix' => 'application'],
		['name' => 'Context#exportScheme', 'url' => '/api/2/applications/{contextId}/scheme/export', 'verb' => 'GET', 'postfix' => 'application'],
		['name' => 'Context#previewSchemeChanges', 'url' => '/api/2/contexts/{contextId}/scheme/preview-changes', 'verb' => 'POST'],
		['name' => 'Context#previewSchemeChanges', 'url' => '/api/2/applications/{contextId}/scheme/preview-changes', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'Context#importScheme', 'url' => '/api/2/contexts/{contextId}/scheme/import', 'verb' => 'POST'],
		['name' => 'Context#importScheme', 'url' => '/api/2/applications/{contextId}/scheme/import', 'verb' => 'POST', 'postfix' => 'application'],
		['name' => 'Context#transfer', 'url' => '/api/2/contexts/{contextId}/transfer', 'verb' => 'PUT'],
		['name' => 'Context#transfer', 'url' => '/api/2/applications/{contextId}/transfer', 'verb' => 'PUT', 'postfix' => 'application'],
		['name' => 'Context#updateContentOrder', 'url' => '/api/2/contexts/{contextId}/pages/{pageId}', 'verb' => 'PUT'],
		['name' => 'Context#updateContentOrder', 'url' => '/api/2/applications/{contextId}/pages/{pageId}', 'verb' => 'PUT', 'postfix' => 'application'],

		['name' => 'Format#index', 'url' => '/api/2/formats', 'verb' => 'GET'],
		['name' => 'Format#show', 'url' => '/api/2/formats/{id}', 'verb' => 'GET', 'requirements' => ['id' => '(\d+)']],
		['name' => 'Format#create', 'url' => '/api/2/formats', 'verb' => 'POST'],
		['name' => 'Format#update', 'url' => '/api/2/formats/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '(\d+)']],
		['name' => 'Format#destroy', 'url' => '/api/2/formats/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '(\d+)']],

		['name' => 'Config#getTableConfig', 'url' => '/api/2/config/table/{id}', 'verb' => 'GET'],
		['name' => 'Config#getViewConfig', 'url' => '/api/2/config/view/{id}', 'verb' => 'GET'],
		['name' => 'Config#setValue', 'url' => '/api/2/config/{key}', 'verb' => 'POST'],
	]
];
