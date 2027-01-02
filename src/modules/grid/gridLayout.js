/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate as t } from '@nextcloud/l10n'
import { isTechnicalNameValid } from '../../shared/utils/columnUtils.js'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW } from '../../shared/constants.ts'

/** The page type of a grid page, as the API returns it. */
export const PAGE_TYPE_GRID = 'grid'

/** The page type of the start page of an application. */
export const PAGE_TYPE_START = 'startpage'

/** The page type of the page that shows the settings of an application as a form. */
export const PAGE_TYPE_SETTINGS = 'settings'
/** A page that shows one row of the table it is bound to. */
export const PAGE_TYPE_DETAIL = 'detail'

/** A page that creates a row of one table from a form in steps */
export const PAGE_TYPE_FORM = 'form'
/** A page that lists the rows of the table or view it is bound to. */
export const PAGE_TYPE_LIST = 'list'

/** Names of this form are kept for the names the server gives pages itself. */
export const PAGE_SLUG_RESERVED = /^page_\d+$/

/** Number of columns of a grid page. */
export const GRID_COLUMNS = 12

/** Smallest number of columns a widget spans. */
export const GRID_MIN_WIDTH = 2

/** Height of one grid row. In pixels on purpose: GridStack takes a number, not a CSS variable. */
export const GRID_CELL_HEIGHT = 80

/** Space between widgets in pixels: two grid baselines of 4px. */
export const GRID_MARGIN = 8

/** Below this canvas width in pixels the grid shows one column. */
export const GRID_BREAKPOINT_SINGLE = 560

/** Below this canvas width in pixels the grid shows six columns. */
export const GRID_BREAKPOINT_MEDIUM = 960

/** Longest title of a widget, as TextHelper::TITLE_MAX_LENGTH on the server. */
export const TITLE_MAX_LENGTH = 200

/** Longest description of a widget, as TextHelper::DESCRIPTION_MAX_LENGTH on the server. */
export const DESCRIPTION_MAX_LENGTH = 2000

/** The theme colours a widget's background and border may take, as the server accepts them. */
export const WIDGET_THEME_COLORS = ['primary', 'success', 'warning', 'error', 'background-dark']

/**
 * A widget style as the API takes it: the theme colours set, or null when none is.
 *
 * @param {{background?: string|null, border?: string|null}|null|undefined} style the style
 * @return {{background: string|null, border: string|null}|null} the style to save
 */
export function widgetStyle(style) {
	const background = WIDGET_THEME_COLORS.includes(style?.background) ? style.background : null
	const border = WIDGET_THEME_COLORS.includes(style?.border) ? style.border : null
	return background === null && border === null ? null : { background, border }
}

/** Blanks at either end of a text, the ones TextHelper::trim() removes on the server. */
const EDGE_BLANKS = /^[\s\p{Z}\u0085\u200B\uFEFF]+|[\s\p{Z}\u0085\u200B\uFEFF]+$/gu

/**
 * Deep copy of plain data. A JSON round-trip also copies reactive proxies, which
 * structuredClone refuses.
 *
 * @param {object|Array|string|number|boolean|null|undefined} value plain data
 * @return {object|Array|string|number|boolean|null} the copy
 */
function copy(value) {
	return JSON.parse(JSON.stringify(value ?? null))
}

/**
 * A text without blanks at either end, including zero width spaces, so a text of blanks
 * only is empty as it is on the server.
 *
 * @param {string|null|undefined} text the text
 * @return {string} the trimmed text
 */
export function trimText(text) {
	return String(text ?? '').replace(EDGE_BLANKS, '')
}

/**
 * @param {string|null|undefined} text the text
 * @return {boolean} whether the server reads the text as empty
 */
export function isBlank(text) {
	return trimText(text) === ''
}

/**
 * @param {Array} widgetTypes the types loaded from the server
 * @param {string} type widget type
 * @return {object|null} that type, or null when the server does not know it
 */
export function findWidgetType(widgetTypes, type) {
	return widgetTypes.find(widgetType => widgetType.type === type) ?? null
}

/**
 * The settings a new widget of this type starts with: every setting at its default.
 *
 * @param {object|null} widgetType a type from the server
 * @return {object} the settings
 */
export function defaultSettings(widgetType) {
	return Object.fromEntries(Object.entries(widgetType?.settings ?? {}).map(([name, setting]) => [name, copy(setting.default)]))
}

/**
 * Deep copy of a grid so edits never touch the stored page until saved.
 *
 * @param {object} grid grid as built by pageToGrid
 * @return {{widgets: Array, layout: Array}} the copy
 */
export function cloneGrid(grid) {
	return {
		widgets: copy(grid?.widgets ?? []),
		layout: copy(grid?.layout ?? []),
	}
}

/**
 * The row below the lowest widget, where a new widget is placed.
 *
 * @param {Array} layout layout items
 * @return {number} the row
 */
export function nextFreeRow(layout) {
	return layout.reduce((max, item) => Math.max(max, (item.gridY ?? 0) + (item.gridHeight ?? 1)), 0)
}

/**
 * The relation ids of the nodes of an application in the order "Edit application" gives
 * them, kept in the content of the start page. Nodes without an order follow by id.
 *
 * @param {object} nodes the nodes of the application by relation id
 * @param {object} content the content of the start page, as {id: {node_rel_id, order}}
 * @return {number[]} the relation ids in order
 */
export function orderedNodeRelIds(nodes, content) {
	const order = new Map(Object.values(content ?? {}).map(entry => [parseInt(entry.node_rel_id), entry.order]))
	return Object.keys(nodes ?? {})
		.map(id => parseInt(id))
		.sort((a, b) => (order.get(a) ?? Infinity) - (order.get(b) ?? Infinity) || a - b)
}

/**
 * @param {number} pageId id of a page of an application
 * @return {string} the id of its tab in the page bar
 */
export function pageTabId(pageId) {
	return 'context-page-tab-' + pageId
}

/**
 * The layout in reading order: by row, then by column.
 *
 * @param {Array} layout layout items
 * @return {Array} a sorted copy
 */
export function sortedLayout(layout) {
	return [...layout].sort((a, b) => (a.gridY - b.gridY) || (a.gridX - b.gridX))
}

/**
 * How many columns the grid shows on a canvas of this width: 12 on a wide one, 6 on a
 * medium one and one on a phone.
 *
 * @param {number} width width of the canvas in pixels
 * @return {number} the number of columns
 */
export function columnsForWidth(width) {
	if (width < GRID_BREAKPOINT_SINGLE) {
		return 1
	}
	return width < GRID_BREAKPOINT_MEDIUM ? 6 : GRID_COLUMNS
}

/**
 * The layout with the positions of the GridStack nodes that changed applied to it.
 *
 * @param {Array} layout layout items
 * @param {Array<{id: string, x: number, y: number, w: number, h: number}>} nodes the changed nodes
 * @return {Array} the updated layout
 */
export function applyNodePositions(layout, nodes) {
	const positions = Object.fromEntries(nodes.map(node => [node.id, node]))
	return layout.map(item => {
		const node = positions[item.widgetId]
		return node ? { ...item, gridX: node.x, gridY: node.y, gridWidth: node.w, gridHeight: node.h } : item
	})
}

/**
 * The grid of a page: its widgets and where they sit. Widgets are keyed by `key`, which
 * is their id for saved widgets; a data widget keeps the node relation of its source.
 *
 * @param {object} page a page as the API returns it
 * @return {{widgets: Array, layout: Array}} the grid
 */
export function pageToGrid(page) {
	const widgets = page?.widgets ?? []
	return {
		widgets: widgets.map(widget => ({
			key: 'w' + widget.id,
			id: widget.id,
			type: widget.type,
			title: widget.title ?? '',
			icon: widget.icon ?? null,
			description: widget.description ?? '',
			// An empty settings map arrives as a JSON array
			settings: Array.isArray(widget.settings) ? {} : copy(widget.settings ?? {}),
			nodeRelId: widget.source?.nodeRelId ?? null,
			parentKey: widget.parentId ? 'w' + widget.parentId : null,
			parentTab: widget.parentTab ?? null,
			// Only managers get the groups
			groups: widget.groups ?? null,
			style: widgetStyle(widget.style),
		})),
		layout: widgets.map(widget => ({
			widgetId: 'w' + widget.id,
			gridX: widget.gridX,
			gridY: widget.gridY,
			gridWidth: widget.gridWidth,
			gridHeight: widget.gridHeight,
		})),
	}
}

/**
 * The table or view a node of the application stands for.
 *
 * @param {object|null|undefined} node a node of the application, as in context.nodes
 * @return {{type: string, id: number}|null} the target, or null for a node of another type
 */
export function nodeTarget(node) {
	if (!node) {
		return null
	}
	const nodeType = parseInt(node.node_type)
	if (nodeType !== NODE_TYPE_TABLE && nodeType !== NODE_TYPE_VIEW) {
		return null
	}
	return { type: nodeType === NODE_TYPE_VIEW ? 'view' : 'table', id: parseInt(node.node_id) }
}

/**
 * The table or view a data widget shows.
 *
 * @param {object} widget a widget of the grid
 * @param {object} nodes the nodes of the application by relation id, as in context.nodes
 * @return {{type: string, id: number}|null} the target, or null when the widget has no source
 * or its table or view left the application
 */
export function widgetTarget(widget, nodes) {
	return nodeTarget(widget?.nodeRelId ? nodes?.[widget.nodeRelId] : null)
}

/**
 * The emoji and title of a table or view.
 *
 * @param {{type: string, id: number}} target the table or view
 * @param {Array} tables tables known to the store
 * @param {Array} views views known to the store
 * @return {string} the title, empty when the store does not know the table or view
 */
export function targetTitle(target, tables, views) {
	const elements = target?.type === 'view' ? views : tables
	const element = target ? elements.find(element => element.id === target.id) : null
	return element ? [element.emoji, element.title].filter(Boolean).join(' ') : ''
}

/**
 * The tables and views of the application a data widget can show, with their titles. A view
 * also names its table, so views with the same title can be told apart.
 *
 * @param {object} nodes the nodes of the application by relation id
 * @param {Array} tables tables known to the store
 * @param {Array} views views known to the store
 * @return {Array<{id: number, label: string}>} one option per table or view, by relation id
 */
export function applicationNodeOptions(nodes, tables, views) {
	// The select shows labels as text, so they are neither escaped nor sanitized
	const options = { escape: false, sanitize: false }
	return Object.values(nodes ?? {}).flatMap(node => {
		const target = nodeTarget(node)
		if (!target) {
			return []
		}
		const title = targetTitle(target, tables, views) || '#' + target.id
		if (target.type !== 'view') {
			return [{ id: parseInt(node.id), label: title }]
		}
		const tableId = views.find(view => view.id === target.id)?.tableId
		const table = tableId ? targetTitle({ type: 'table', id: tableId }, tables, views) : ''
		return [{
			id: parseInt(node.id),
			label: table
				? t('tables', '{title} (view of {table})', { title, table }, undefined, options)
				: t('tables', '{title} (view)', { title }, undefined, options),
		}]
	})
}

/**
 * The tables of the application a detail page can be bound to. Views are left out: a detail
 * page shows one row, and a row belongs to a table.
 *
 * @param {object} nodes the nodes of the application by relation id
 * @param {Array} tables tables known to the store
 * @return {Array<{id: number, label: string}>} one option per table, by relation id
 */
export function applicationTableOptions(nodes, tables) {
	return Object.values(nodes ?? {}).flatMap(node => {
		const target = nodeTarget(node)
		if (target?.type !== 'table') {
			return []
		}
		return [{ id: parseInt(node.id), label: targetTitle(target, tables, []) || '#' + target.id }]
	})
}

/**
 * The widgets of a grid as the API saves them. A saved widget keeps its id and names the
 * node relation it shows, or null. The source never depends on the loaded widget types,
 * so a save without them keeps the tables of data widgets. A widget carries its groups
 * when the builder changed them from the stored page, or when it is new and has any;
 * without them the server keeps the groups a widget has. Groups cleared by the builder
 * are sent as null, for everyone.
 *
 * @param {{widgets: Array, layout: Array}} grid the grid
 * @param {object|null} page the page as stored, to tell which groups changed
 * @return {Array} the widgets to save
 */
export function gridToWidgets(grid, page = null) {
	const storedGroups = Object.fromEntries((page?.widgets ?? []).map(widget => [widget.id, sortedGroups(widget.groups)]))
	const positions = Object.fromEntries(grid.layout.map(item => [item.widgetId, item]))
	const placed = grid.widgets.filter(widget => positions[widget.key])
	const indexOfKey = Object.fromEntries(placed.map((widget, index) => [widget.key, index]))
	return placed.map(widget => {
		const { gridX, gridY, gridWidth, gridHeight } = positions[widget.key]
		const saved = {
			type: widget.type,
			title: trimText(widget.title) || null,
			icon: widget.icon || null,
			description: trimText(widget.description) || null,
			gridX,
			gridY,
			gridWidth,
			gridHeight,
			settings: copy(widget.settings ?? {}),
			source: widget.nodeRelId ? { nodeRelId: widget.nodeRelId } : null,
			style: widgetStyle(widget.style),
		}
		if (widget.id) {
			saved.id = widget.id
		}
		const groupsChanged = widget.id
			? storedGroups[widget.id] !== undefined && storedGroups[widget.id] !== sortedGroups(widget.groups)
			: (widget.groups ?? []).length > 0
		if (groupsChanged) {
			// an empty list would limit the widget to no group; cleared groups mean everyone
			saved.groups = (widget.groups ?? []).length > 0 ? [...widget.groups] : null
		}
		if (widget.parentKey && indexOfKey[widget.parentKey] !== undefined) {
			saved.parentIndex = indexOfKey[widget.parentKey]
			saved.parentTab = widget.parentTab
		}
		return saved
	})
}

/**
 * The tabs of a tabs widget, each a key that stays when the tab is renamed or moved and a title.
 *
 * @param {object} settings the settings of the widget
 * @return {Array<{key: string, title: string}>} the tabs in their order
 */
export function widgetTabs(settings) {
	return Array.isArray(settings?.tabs) ? settings.tabs : []
}

/**
 * A key for a new tab, unlike the keys of the other tabs: twelve hex digits, as the server
 * makes them, so widgets can be put in the tab before it is saved.
 *
 * @param {Array<{key: string}>} tabs the tabs of the widget
 * @return {string} the key
 */
export function newTabKey(tabs = []) {
	const taken = new Set(tabs.map(tab => tab.key))
	let key
	do {
		key = Array.from(crypto.getRandomValues(new Uint8Array(6)), byte => byte.toString(16).padStart(2, '0')).join('')
	} while (taken.has(key))
	return key
}

/**
 * Whether a required setting still needs a value, by the same rule as the server: a list of
 * tabs needs at least one tab and a title for each, a list of numbers or links at least one
 * item, a link a target, any other setting a text that is not blank.
 *
 * @param {object} setting the schema of the setting
 * @param {Array|string|null|undefined} value its value
 * @return {boolean} whether it is still empty
 */
export function isMissingSetting(setting, value) {
	if (setting.type === 'tabs') {
		return !Array.isArray(value) || value.length === 0 || value.some(tab => isBlank(tab?.title))
	}
	if (setting.type === 'column') {
		return !Number.isInteger(value) || value < 1
	}
	if (setting.type === 'table') {
		const headers = value?.headers ?? []
		return headers.length === 0 || headers.some(header => isBlank(header))
	}
	if (setting.type === 'stats' || setting.type === 'links') {
		return !Array.isArray(value) || value.length === 0
	}
	if (setting.type === 'link') {
		return !isLinkSet(value)
	}
	return isBlank(value)
}

/**
 * @param {object|null|undefined} link a link setting
 * @return {boolean} whether it names a kind and a target
 */
function isLinkSet(link) {
	return !!link && typeof link === 'object' && !Array.isArray(link) && !!link.kind && !isBlank(link.target)
}

/**
 * Whether a setting must have a value: it is required, or its `requiredWhen` names another
 * setting that has one of the listed values, as the server checks it.
 *
 * @param {object} setting the schema of the setting
 * @param {object} settings the values of every setting of the widget
 * @param {object} schema the schema of every setting of the widget
 * @return {boolean} whether it is required now
 */
export function isRequiredSetting(setting, settings, schema) {
	if (setting.required) {
		return true
	}
	const condition = setting.requiredWhen
	if (!condition) {
		return false
	}
	const other = settings?.[condition.setting] ?? schema?.[condition.setting]?.default
	return (condition.in ?? []).includes(other)
}

/**
 * Whether an item of a list setting misses what the server needs: each number a label of at
 * most TITLE_MAX_LENGTH characters and a column for a calculation that is not a count, each
 * link a label of at most TITLE_MAX_LENGTH characters and a target.
 *
 * @param {object} setting the schema of the setting
 * @param {unknown} value its value
 * @return {boolean} whether an item is incomplete
 */
export function hasIncompleteItem(setting, value) {
	if (!Array.isArray(value)) {
		return false
	}
	const badLabel = label => isBlank(label) || trimText(label).length > TITLE_MAX_LENGTH
	if (setting.type === 'stats') {
		return value.some(stat => badLabel(stat?.label) || ((stat?.aggregate ?? 'count') !== 'count' && isBlank(stat?.field)))
	}
	if (setting.type === 'links') {
		return value.some(item => badLabel(item?.label) || !isLinkSet(item?.link))
	}
	return false
}

/**
 * The titles of the settings a widget still needs before the server accepts it.
 *
 * @param {object} schema the schema of every setting of the widget type
 * @param {object} settings the values of the settings
 * @return {string[]} the titles of the incomplete settings
 */
export function missingSettings(schema, settings) {
	const missing = []
	for (const [name, setting] of Object.entries(schema ?? {})) {
		const value = settings?.[name]
		if ((isRequiredSetting(setting, settings, schema) && isMissingSetting(setting, value)) || hasIncompleteItem(setting, value)) {
			missing.push(setting.title)
		}
	}
	return missing
}

/**
 * Moves the widgets of the tabs a tabs widget no longer has onto the page, below the widgets
 * there. The widgets of one tab keep their places relative to each other.
 *
 * @param {{widgets: Array, layout: Array}} grid the grid
 * @param {string} tabsKey the key of the tabs widget
 * @param {Array<{key: string}>} tabs the tabs it keeps
 * @return {{widgets: Array, layout: Array}} the grid with those widgets on the page
 */
export function releaseRemovedTabs(grid, tabsKey, tabs) {
	const kept = new Set(tabs.map(tab => tab.key))
	const groups = new Map()
	for (const widget of grid.widgets) {
		if (widget.parentKey === tabsKey && !kept.has(widget.parentTab)) {
			groups.set(widget.parentTab, [...(groups.get(widget.parentTab) ?? []), widget.key])
		}
	}
	if (groups.size === 0) {
		return grid
	}
	const moved = {}
	let top = nextFreeRow(levelLayout(grid))
	for (const keys of groups.values()) {
		const items = grid.layout.filter(item => keys.includes(item.widgetId))
		if (items.length === 0) {
			continue
		}
		const offset = top - Math.min(...items.map(item => item.gridY))
		for (const item of items) {
			moved[item.widgetId] = { ...item, gridY: item.gridY + offset }
		}
		top = nextFreeRow(Object.values(moved))
	}
	return {
		widgets: grid.widgets.map(widget => moved[widget.key] ? { ...widget, parentKey: null, parentTab: null } : widget),
		layout: grid.layout.map(item => moved[item.widgetId] ?? item),
	}
}

/**
 * The layout of one level of a grid: the widgets on the page itself, or those in one tab.
 *
 * @param {{widgets: Array, layout: Array}} grid the grid
 * @param {string|null} parentKey the key of the tabs widget, or null for the page itself
 * @param {string|null} tab the key of the tab
 * @return {Array} the layout items of that level
 */
export function levelLayout(grid, parentKey = null, tab = null) {
	const level = new Set(grid.widgets
		.filter(widget => (widget.parentKey ?? null) === parentKey && (parentKey === null || widget.parentTab === tab))
		.map(widget => widget.key))
	return grid.layout.filter(item => level.has(item.widgetId))
}

/**
 * The layout with the items of one level replaced by their new positions.
 *
 * @param {Array} layout the whole layout
 * @param {Array} levelItems changed items of one level
 * @return {Array} the whole layout
 */
export function mergeLayout(layout, levelItems) {
	const changed = Object.fromEntries(levelItems.map(item => [item.widgetId, item]))
	return layout.map(item => changed[item.widgetId] ?? item)
}

/**
 * The pages of an application in the order of its page bar: the start page, then the grid,
 * detail and list pages in the order they were added.
 *
 * @param {object} context an application as the API returns it
 * @return {Array} its pages
 */
export function contextPages(context) {
	const pages = Object.values(context?.pages ?? {})
	return [
		...pages.filter(page => page.page_type === PAGE_TYPE_START),
		...pages.filter(page => [PAGE_TYPE_GRID, PAGE_TYPE_DETAIL, PAGE_TYPE_FORM, PAGE_TYPE_LIST].includes(page.page_type)).sort((a, b) => a.id - b.id),
		...pages.filter(page => page.page_type === PAGE_TYPE_SETTINGS),
	]
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {boolean} whether it is the start page of its application
 */
export function isStartPage(page) {
	return (page?.pageType ?? page?.page_type) === PAGE_TYPE_START
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {boolean} whether it shows one row of the table it is bound to
 */
export function isDetailPage(page) {
	return (page?.pageType ?? page?.page_type) === PAGE_TYPE_DETAIL
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {boolean} whether it lists the rows of the table or view it is bound to
 */
export function isListPage(page) {
	return (page?.pageType ?? page?.page_type) === PAGE_TYPE_LIST
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {boolean} whether it holds the settings of the application
 */
export function isSettingsPage(page) {
	return (page?.pageType ?? page?.page_type) === PAGE_TYPE_SETTINGS
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {boolean} whether it adds a row to the table it is bound to
 */
export function isFormPage(page) {
	return (page?.pageType ?? page?.page_type) === PAGE_TYPE_FORM
}

/**
 * The row a detail page shows.
 *
 * @param {object} page the detail page, as the API returns it
 * @param {object} nodes the nodes of the application by relation id, as in context.nodes
 * @param {string|number|undefined} rowId the row id in the route
 * @return {{tableId: number, rowId: number}|null} the row, or null when the page is no detail
 * page, has no table bound or the route names no row
 */
export function detailRowTarget(page, nodes, rowId) {
	const target = isDetailPage(page) ? nodeTarget(page.nodeRelId ? nodes?.[page.nodeRelId] : null) : null
	const id = parseInt(rowId)
	if (target?.type !== 'table' || !(id > 0)) {
		return null
	}
	return { tableId: target.id, rowId: id }
}

/**
 * The detail page of an application that shows rows of a table.
 *
 * @param {object} context the application, with its pages and nodes
 * @param {number} tableId the table
 * @return {object|null} the first detail page bound to that table, as listed in the application
 */
export function detailPageForTable(context, tableId) {
	return contextPages(context).find(page => {
		if (!isDetailPage(page) || !page.node_rel_id) {
			return false
		}
		const target = nodeTarget(context.nodes?.[page.node_rel_id])
		return target?.type === 'table' && target.id === tableId
	}) ?? null
}

/**
 * The title of a row: the value of the column the table shows as a card title, or else of
 * its first one-line text column, or else of its first text column. A row without one is
 * called by its id.
 *
 * @param {object} row the row as api/2 returns it, with data as a list of {columnId, value}
 * @param {Array} columns the columns of its table, as parsed column objects or as the API returns them
 * @param {number|null|undefined} titleColumnId the column the table shows as a card title
 * @return {string} the title
 */
export function rowTitle(row, columns, titleColumnId) {
	const isText = column => String(column?.type ?? '').startsWith('text')
	const isTextLine = column => column?.type === 'text-line' || (column?.type === 'text' && column?.subtype === 'line')
	const column = (columns ?? []).find(column => column.id === titleColumnId)
		?? (columns ?? []).find(isTextLine)
		?? (columns ?? []).find(isText)
		?? null
	const cell = column ? (row?.data ?? []).find(cell => cell?.columnId === column.id) : null
	const value = cell && cell.value !== null && cell.value !== undefined && cell.value !== ''
		? String(typeof column.getValueString === 'function' ? column.getValueString(cell) ?? '' : cell.value)
		: ''
	return value.trim() || t('tables', 'Row {id}', { id: row?.id })
}

/**
 * The fields of a row as label and value, in the order of the columns.
 *
 * @param {object|null} row the row as api/2 returns it, with data as a list of {columnId, value}
 * @param {Array} columns the columns of its table
 * @return {Array<{key: string, label: string, value: string}>} one item per column
 */
export function rowFields(row, columns) {
	const cells = new Map((row?.data ?? []).map(cell => [cell?.columnId, cell]))
	return (columns ?? []).filter(column => column.id > 0).map(column => {
		const stored = cells.get(column.id)
		const storedEmpty = !stored || stored.value === null || stored.value === undefined || stored.value === ''
		// A row without a cell holds the column default; for a single selection that is an option id
		const defaultOption = storedEmpty && column.type === 'selection' && !column.subtype && /^\d+$/.test(String(column.selectionDefault ?? ''))
			? Number(column.selectionDefault)
			: null
		const cell = defaultOption !== null ? { columnId: column.id, value: defaultOption } : stored
		const empty = storedEmpty && defaultOption === null
		return { key: 'column-' + column.id, label: column.title, value: empty ? '' : cellDisplayString(column, cell) }
	})
}

/**
 * @param {object} column the column of the cell
 * @param {object} cell the cell
 * @return {string} the cell as a reader sees it
 */
function cellDisplayString(column, cell) {
	if (typeof column.getDisplayString === 'function') {
		return column.getDisplayString(cell) ?? ''
	}
	return String(typeof column.getValueString === 'function' ? column.getValueString(cell) ?? '' : cell.value)
}

/**
 * Who made a row and when, and who changed it last and when.
 *
 * @param {object|null} row the row as api/2 returns it
 * @return {Array<{key: string, label: string, value: string}>} the metadata items
 */
export function rowMetadata(row) {
	return [
		{ key: 'id', label: t('tables', 'ID'), value: row?.id ? String(row.id) : '' },
		{ key: 'createdBy', label: t('tables', 'Created by'), value: row?.createdBy ?? '' },
		{ key: 'createdAt', label: t('tables', 'Created at'), value: row?.createdAt ?? '' },
		{ key: 'lastEditBy', label: t('tables', 'Last edited by'), value: row?.lastEditBy ?? '' },
		{ key: 'lastEditAt', label: t('tables', 'Last edited at'), value: row?.lastEditAt ?? '' },
	]
}

/**
 * @param {object} page a page as the API returns it, or as listed in an application
 * @return {string} its title; the start page is called Home until it gets one, and any
 *                  other page without one goes by its slug
 */
export function pageTitle(page) {
	return page?.title || (isStartPage(page) ? t('tables', 'Home') : (page?.slug ?? ''))
}

/**
 * Why a slug typed for a page cannot be used. An empty name is fine: the server then
 * names the page itself.
 *
 * @param {string} name the name as typed
 * @return {string|null} the reason, or null when the name can be used
 */
export function pageSlugError(name) {
	if (!name) {
		return null
	}
	if (name.length > 200 || !isTechnicalNameValid(name)) {
		return t('tables', 'Use lower case letters, digits and underscores, starting with a letter.')
	}
	if (PAGE_SLUG_RESERVED.test(name)) {
		return t('tables', 'Names like page_1 are given automatically. Choose another name.')
	}
	return null
}

/**
 * @param {string[]|null|undefined} groups group ids
 * @return {string} the ids in a stable order, to compare two lists
 */
function sortedGroups(groups) {
	return JSON.stringify([...(groups ?? [])].sort())
}

/**
 * A layout item moved or resized by one step, kept inside the grid.
 *
 * @param {object} item the layout item
 * @param {{gridX?: number, gridY?: number, gridWidth?: number, gridHeight?: number}} change the step
 * @return {object} the moved item
 */
export function movedItem(item, change) {
	const gridWidth = Math.min(GRID_COLUMNS, Math.max(GRID_MIN_WIDTH, item.gridWidth + (change.gridWidth ?? 0)))
	return {
		...item,
		gridWidth,
		gridHeight: Math.max(1, item.gridHeight + (change.gridHeight ?? 0)),
		gridX: Math.min(GRID_COLUMNS - gridWidth, Math.max(0, item.gridX + (change.gridX ?? 0))),
		gridY: Math.max(0, item.gridY + (change.gridY ?? 0)),
	}
}
