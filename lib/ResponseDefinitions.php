<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * This file is needed, because API extractor will only read this one and not all the php files
 * Otherwise API extractor won't know all the return types...
 */

namespace OCA\Tables;

/**
 * @psalm-type TablesView = array{
 * 	id: int,
 *  uuid: string|null,
 * 	title: string,
 * 	technicalName: string|null,
 * 	emoji: string|null,
 *  tableId: int,
 * 	ownership: string,
 * 	ownerDisplayName: string|null,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *  description: string|null,
 *  columns: list<int>,
 *  columnSettings: list<array{columnId: int, order: int, readonly: bool, mandatory: bool}>,
 *  sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>,
 *  filter: list<list<array{columnId: int, operator: 'begins-with'|'ends-with'|'contains'|'does-not-contain'|'contains-item'|'is-equal'|'is-not-equal'|'is-greater-than'|'is-greater-than-or-equal'|'is-lower-than'|'is-lower-than-or-equal'|'is-empty', value: string|int|float|list<array{id: int, label: string, uuid?: string}>}>>,
 *  layout: 'table'|'tiles'|'gallery',
 *  viewSettings: array{cardBackgroundSource: int|null, cardTitleSource: int|null},
 * 	isShared: bool,
 *	favorite: bool,
 * 	onSharePermissions: ?array{
 * 		read: bool,
 * 		create: bool,
 *     	update: bool,
 * 		delete: bool,
 * 		manage: bool,
 * 	},
 *  hasShares: bool,
 *  rowsCount: int,
 *  isFederated: bool,
 *  sidebarOrder: int|null,
 * }
 *
 * @psalm-type TablesTable = array{
 * 	id: int,
 *  uuid: string,
 * 	title: string,
 * 	emoji: string|null,
 * 	ownership: string,
 * 	ownerDisplayName: string,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *	archived: bool,
 *	favorite: bool,
 * 	isShared: bool,
 * 	onSharePermissions: ?array{
 * 		read: bool,
 * 		create: bool,
 *     	update: bool,
 * 		delete: bool,
 * 		manage: bool,
 * 	},
 *  hasShares: bool,
 *  rowsCount: int,
 *  description: string,
 *  views: list<TablesView>,
 *  columnsCount: int,
 *  columnOrder: list<array{columnId: int, order: int}>,
 *  sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>,
 *  isFederated: bool,
 * }
 *
 * @psalm-type TablesTag = array{
 *     id: int,
 *     name: string,
 * }
 *
 * @psalm-type TablesTagList = array{
 *     tags: list<TablesTag>,
 *     canCreate: bool,
 * }
 *
 * @psalm-type TablesIndex = array{
 * 	tables: list<TablesTable>,
 *  views: list<TablesView>,
 * }
 *
 * @psalm-type TablesRow = array{
 * 	id: int,
 *    uuid: ?string,
 * 	tableId: int,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *  data: ?array{columnId: int, value: mixed},
 *  dataByAlias: array<string, array{columnId: int, value: mixed}>,
 *  lock?: ?TablesRowLock,
 * }
 *
 * @psalm-type TablesRowPage = array{
 * 	results: list<TablesRow>,
 * 	total: int,
 * 	limit: int,
 * 	page: int,
 * 	pages: int,
 * }
 *
 * @psalm-type TablesRowLock = array{
 * 	rowId: int,
 * 	userId: string,
 * 	expiresAt: string,
 * }
 *
 * @psalm-type TablesPublicRowLock = array{
 * 	rowId: int,
 * 	expiresAt: string,
 * }
 *
 * @psalm-type TablesContact = array{
 * 	uid: string,
 * 	available: bool,
 * 	displayName: ?string,
 * 	organisation: ?string,
 * 	email: ?string,
 * }
 *
 * @psalm-type TablesRowAuditChange = array{
 * 	columnId: int,
 * 	old: mixed,
 * 	new: mixed,
 * }
 *
 * @psalm-type TablesRowAuditEntry = array{
 * 	id: int,
 * 	tableId: int,
 * 	rowId: int,
 * 	action: 'create'|'update'|'delete',
 * 	userId: ?string,
 * 	createdAt: string,
 * 	changes: list<TablesRowAuditChange>,
 * }
 *
 * @psalm-type TablesRowRelationGroup = array{
 *   columnId: int,
 *   columnTitle: string,
 *   tableId: int,
 *   tableTitle: string,
 *   total: int,
 *   rows: list<array{tableId: int, rowId: int, title: string}>,
 * }
 *
 * @psalm-type TablesRowAuditPage = array{
 * 	results: list<TablesRowAuditEntry>,
 * 	total: int,
 * 	limit: int,
 * 	page: int,
 * 	pages: int,
 * }
 *
 * @psalm-type TablesCalendarItem = array{
 * 	uid: string,
 * 	available: bool,
 * 	type: 'event'|'task'|null,
 * 	title: ?string,
 * 	start: ?string,
 * 	end: ?string,
 * 	calendar: ?string,
 * }
 *
 * @psalm-type TablesRowSelf = array{
 * 	id: int,
 * 	uuid: ?string,
 * 	tableId: int,
 * 	createdBy: ?string,
 * 	createdAt: ?string,
 * 	updatedBy: ?string,
 * 	updatedAt: ?string,
 * 	lockedBy?: ?string,
 * 	lockedUntil?: ?string,
 * }
 *
 * @psalm-type TablesRowLink = array{
 * 	title: string,
 * 	url: string,
 * 	providerId: string,
 * }
 *
 * @psalm-type TablesRowUsergroup = array{
 * 	id: string,
 * 	type: int,
 * 	displayName: string,
 * }
 *
 * @psalm-type TablesRowObjectValue = string|int|float|bool|list<int>|list<string|int|float>|TablesRowLink|list<TablesRowUsergroup>|TablesContact|TablesCalendarItem
 *
 * @psalm-type TablesRowRelationTarget = array{'@self': TablesRowSelf}&array<string, TablesRowObjectValue|TablesRowSelf|null>
 *
 * @psalm-type TablesRowObject = array{'@self': TablesRowSelf}&array<string, TablesRowObjectValue|TablesRowSelf|TablesRowRelationTarget|list<TablesRowRelationTarget|string|int>|null>
 *
 * @psalm-type TablesRowObjectPage = array{
 * 	results: list<TablesRowObject>,
 * 	total: int,
 * 	limit: int,
 * 	page: int,
 * 	pages: int,
 * }
 *
 * @psalm-type TablesRowSelfInput = array{
 * 	id?: int,
 * 	uuid?: ?string,
 * 	tableId?: int,
 * 	createdBy?: ?string,
 * 	createdAt?: ?string,
 * 	updatedBy?: ?string,
 * 	updatedAt?: ?string,
 * }
 *
 * @psalm-type TablesRowLinkInput = array{
 * 	title?: string,
 * 	url: string,
 * 	providerId?: string,
 * }
 *
 * @psalm-type TablesRowUsergroupInput = array{
 * 	id: string,
 * 	type: int,
 * 	displayName?: string,
 * }
 *
 * @psalm-type TablesRowInputValue = string|int|float|bool|list<int>|TablesRowLinkInput|list<TablesRowUsergroupInput>
 *
 * @psalm-type TablesRowCellInput = array{
 * 	columnId: int,
 * 	value: TablesRowInputValue|null,
 * }
 *
 * @psalm-type TablesRowValidationError = array{
 * 	message: string,
 * 	errors: array<string, string>,
 * }
 *
 * @psalm-type TablesPublicRow = array{
 *    id: int,
 *    uuid: ?string,
 *    createdAt: string,
 *    lastEditAt: string,
 *    data: ?array{columnId: int, value: mixed},
 *    dataByAlias: array<string, array{columnId: int, value: mixed}>,
 *  }
 *
 * @psalm-type TablesLinkShare = array{
 *    shareToken: string,
 *    url: string,
 *  }
 *
 * @psalm-type TablesShare = array{
 * 	id: int,
 * 	sender: string,
 * 	receiver: string,
 *  receiverDisplayName: string|null,
 * 	receiverType: string,
 * 	nodeId: int,
 * 	nodeType: string,
 * 	permissionRead: bool|null,
 *  permissionCreate: bool|null,
 *  permissionUpdate: bool|null,
 *  permissionDelete: bool|null,
 * 	permissionManage: bool|null,
 *  token: string|null,
 *  password: string|null,
 *  createdAt: string,
 *  lastEditAt: string,
 * }
 *
 * @psalm-type TablesColumn = array{
 *  id: int,
 *  uuid: string|null,
 *  title: string,
 *  technicalName: string|null,
 *  tableId: int,
 *  createdBy: string,
 *  createdByDisplayName: string|null,
 *  createdAt: string,
 *  lastEditBy: string,
 *  lastEditByDisplayName: string|null,
 *  lastEditAt: string,
 *  type: string,
 *  subtype: string,
 *  format: ?string,
 *  broken: bool,
 *  failingValuesCount: int|null,
 *  failingValuesCountPending: bool,
 *  mandatory: bool|null,
 *  description: string|null,
 *  numberDefault: float|null,
 *  numberMin: float|null,
 *  numberMax: float|null,
 *  numberDecimals: int|null,
 *  numberPrefix: string,
 *  numberSuffix: string,
 *  textDefault: string|null,
 *  textAllowedPattern: string|null,
 *  textMaxLength: int|null,
 *  textUnique: bool|null,
 *  selectionOptions: list<array{id: int, label: string, uuid?: string}>|null,
 *  selectionDefault: string|null,
 *  datetimeDefault: string|null,
 *  usergroupDefault: list<array<string, mixed>>,
 *  usergroupMultipleItems: bool|null,
 *  usergroupSelectUsers: bool|null,
 *  usergroupSelectGroups: bool|null,
 *  usergroupSelectTeams: bool|null,
 *  showUserStatus: bool|null,
 *  viewColumnInformation: ?array{
 *     columnId: int,
 *     order: int,
 *     readonly: bool,
 *     mandatory: bool,
 *  },
 *  customSettings: array{
 *     width?: int,
 *     showPreview?: bool,
 *     imagePreviewSize?: int,
 *     relationType?: 'table'|'view',
 *     targetId?: int,
 *     labelColumn?: int,
 *  },
 * }
 *
 * @psalm-type TablesPublicColumn = array{
 *   id: int,
 *   title: string,
 *   technicalName: string,
 *   createdAt: string,
 *   lastEditAt: string,
 *   type: string,
 *   subtype: string,
 *   format: ?string,
 *   broken: bool,
 *   mandatory: bool,
 *   description: string,
 *   orderWeight: int,
 *   numberDefault: float,
 *   numberMin: float,
 *   numberMax: float,
 *   numberDecimals: int,
 *   numberPrefix: string,
 *   numberSuffix: string,
 *   textDefault: string,
 *   textAllowedPattern: string,
 *   textMaxLength: int,
 *   textUnique: bool,
 *   selectionOptions: string,
 *   selectionDefault: string,
 *   datetimeDefault: string,
 *   usergroupDefault: string,
 *   usergroupMultipleItems: bool,
 *   usergroupSelectUsers: bool,
 *   usergroupSelectGroups: bool,
 *   usergroupSelectTeams: bool,
 *   showUserStatus: bool,
 *   viewColumnInformation: ?array{
 *      columnId: int,
 *      order: int,
 *      readonly: bool,
 *      mandatory: bool,
 *   },
 *   customSettings: ?array{
 *      width?: int,
 *      showPreview?: bool,
 *      imagePreviewSize?: int,
 *      relationType?: 'table'|'view',
 *      targetId?: int,
 *      labelColumn?: int,
 *   },
 *  }
 *
 * @psalm-type TablesImportState = array{
 *  found_columns_count: int,
 *  matching_columns_count: int,
 *  created_columns_count: int,
 *  inserted_rows_count: int,
 *  updated_rows_count: int,
 *  errors_parsing_count: int,
 *  errors_count: int,
 *  row_errors: list<array{row: int, message: string}>,
 * }
 *
 * @psalm-type TablesContext = array{
 *   id: int,
 *   name: string,
 *   slug: string,
 *   iconName: string,
 *   description: string,
 *   owner: string,
 *   ownerType: int,
 *   canManage?: bool,
 * }
 *
 * @psalm-type TablesWidgetTab = array{key: string, title: string}
 *
 * @psalm-type TablesWidgetFilter = array{field: string, operator: string, value: string}
 *
 * @psalm-type TablesWidgetStat = array{label: string, aggregate: string, field: string}
 *
 * @psalm-type TablesWidgetLink = array{kind: 'page'|'table'|'view'|'url', target: string, targetUuid?: string, broken?: true}
 *
 * @psalm-type TablesWidgetLinkItem = array{label: string, link: TablesWidgetLink, icon?: string}
 *
 * @psalm-type TablesWidgetFilterCondition = array{columnId: int, operator: string, value: mixed}
 *
 * @psalm-type TablesWidgetTextTable = array{headers: list<string>, rows: list<list<string>>}
 *
 * @psalm-type TablesWidgetValue = string|int|float|null|list<TablesWidgetTab>|list<TablesWidgetFilter>|list<list<TablesWidgetFilterCondition>>|list<TablesWidgetStat>|TablesWidgetLink|list<TablesWidgetLinkItem>|TablesWidgetTextTable
 *
 * @psalm-type TablesWidgetSettingSchema = array{
 *   type: 'string'|'text'|'enum'|'url'|'field'|'tabs'|'file'|'column'|'number'|'filter'|'filterGroups'|'stats'|'link'|'links'|'icon'|'table',
 *   title: string,
 *   default: TablesWidgetValue,
 *   options?: list<array{value: string, label: string}>,
 *   required?: bool,
 *   requiredWhen?: array{setting: string, in: list<string>},
 *   maxItems?: int,
 *   withIcon?: bool,
 *   hint?: string,
 *   mimeTypes?: list<string>,
 *   columnType?: string,
 * }
 *
 * @psalm-type TablesWidgetType = array{
 *   type: string,
 *   title: string,
 *   defaultWidth: int,
 *   defaultHeight: int,
 *   hasSource: bool,
 *   settings: array<string, TablesWidgetSettingSchema>|\stdClass,
 * }
 *
 * @psalm-type TablesWidgetInput = array{
 *   id?: int,
 *   type: string,
 *   title?: string,
 *   icon?: string,
 *   description?: string,
 *   gridX: int,
 *   gridY: int,
 *   gridWidth: int,
 *   gridHeight: int,
 *   settings?: array<string, TablesWidgetValue>,
 *   source?: array{nodeRelId: int},
 *   parentIndex?: int,
 *   parentId?: int,
 *   parentTab?: string,
 *   style?: ?array{background?: ?string, border?: ?string},
 *   groups?: ?list<string>,
 * }
 *
 * @psalm-type TablesWidget = array{
 *   id: int,
 *   type: string,
 *   title: ?string,
 *   icon: ?string,
 *   description: ?string,
 *   gridX: int,
 *   gridY: int,
 *   gridWidth: int,
 *   gridHeight: int,
 *   settings: array<string, TablesWidgetValue>|\stdClass,
 *   source: ?array{nodeRelId: int},
 *   parentId: ?int,
 *   parentTab: ?string,
 *   style: ?array{background: ?string, border: ?string},
 *   groups?: list<string>|null,
 * }
 *
 * @psalm-type TablesApplicationSettings = array{
 *   contextId: int,
 *   schema: array<string, mixed>|\stdClass,
 *   values: array<string, mixed>|\stdClass,
 * }
 *
 * @psalm-type TablesApplicationPreferences = array{
 *   contextId: int,
 *   preferences: array<string, mixed>|\stdClass,
 * }
 *
 * @psalm-type TablesSidebarTab = array{
 *   tab: string,
 *   visible: bool,
 *   columnIds: list<int>,
 * }
 *
 * @psalm-type TablesFormStep = array{
 *   title: ?string,
 *   columns: list<int>,
 * }
 *
 * @psalm-type TablesFormConfig = array{
 *   steps: list<TablesFormStep>,
 *   afterSubmit: string,
 *   confirmation: ?string,
 * }
 *
 * @psalm-type TablesPageListSort = array{columnId: int, mode: 'ASC'|'DESC'}
 *
 * @psalm-type TablesPageList = array{
 *   columns: list<int>,
 *   sort: list<TablesPageListSort>,
 *   quickFilters: list<int>,
 *   opensDetail: bool,
 * }
 *
 * @psalm-type TablesPage = array{
 *   id: int,
 *   contextId: int,
 *   pageType: string,
 *   slug: string,
 *   title: ?string,
 *   icon: ?string,
 *   description: ?string,
 *   settings: ?array<string, mixed>,
 *   version: int,
 *   nodeRelId: ?int,
 *   sidebar: list<TablesSidebarTab>,
 *   form: ?TablesFormConfig,
 *   listSettings: ?TablesPageList,
 *   widgets: list<TablesWidget>,
 *   groups?: list<string>|null,
 * }
 *
 * @psalm-type TablesAppTemplate = array{
 *   id: int,
 *   name: string,
 *   ownerId: string,
 *   createdAt: int,
 *   instanceWide: bool,
 *   hasRows: bool,
 * }
 *
 * @psalm-type TablesMenuTarget = array{pageId: int}|array{nodeRelId: int}|array{url: string}
 *
 * @psalm-type TablesMenuItem = array{
 *   id: int,
 *   contextId: int,
 *   parentId: ?int,
 *   title: ?string,
 *   displayTitle: string,
 *   icon: ?string,
 *   description: ?string,
 *   target: TablesMenuTarget|null,
 *   groups?: list<string>|null,
 * }
 *
 * @psalm-type TablesMenuSchemeTarget = array{page: string}|array{table: string}|array{view: string}|array{url: string}
 *
 * @psalm-type TablesMenuSchemeItem = array{
 *   parent?: ?int,
 *   title?: ?string,
 *   displayTitle?: string,
 *   icon?: ?string,
 *   description?: ?string,
 *   target?: TablesMenuSchemeTarget|null,
 * }
 *
 * @psalm-type TablesContextNavigation = array{
 *     id: int,
 *     shareId: int,
 *     displayMode: int,
 *     userId: string,
 * }
 *
 * @psalm-type TablesNotifyConfig = array{
 *     notify-assigned: bool,
 *     notify-column: bool,
 *     notify-row: bool,
 * }
 *
 * @psalm-type TablesFormat = array{
 *     id: int,
 *     technicalName: string,
 *     label: string,
 *     example: ?string,
 *     type: string,
 *     rule: array<string, mixed>,
 *     enabled: bool,
 *     version: string,
 *     createdAt: string,
 *     createdBy: ?string,
 *     updatedAt: string,
 *     updatedBy: ?string,
 * }
 */
class ResponseDefinitions {
}
