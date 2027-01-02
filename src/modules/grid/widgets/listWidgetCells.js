/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { defaultColumns, defaultTitleColumn } from './titleColumn.js'

/**
 * The columns a list widget shows: those named in its settings, in that order, or the first
 * few when it names none, led by the column that names a row. A name the viewer cannot read
 * is left out.
 *
 * @param {Array} columns the columns of the source
 * @param {string} names technical names or column ids, separated by commas
 * @param {number} fallback how many columns to show without names
 * @return {Array} the columns to show
 */
export function chosenColumns(columns, names, fallback) {
	const wanted = String(names ?? '').split(',').map(name => name.trim()).filter(Boolean)
	if (wanted.length === 0) {
		return defaultColumns(columns, fallback)
	}
	return wanted
		.map(name => columns.find(column => column.technicalName === name || String(column.id) === name))
		.filter(Boolean)
}

/**
 * The text of a cell as the list shows it.
 *
 * @param {{data: Array<{columnId: number, value: (string|number|boolean|Array|object|null)}>}} row a row of the listing
 * @param {object} column the column
 * @return {string} the text
 */
export function cellText(row, column) {
	const value = (row.data ?? []).find(cell => cell.columnId === column.id)?.value
	if (value === null || value === undefined) {
		return ''
	}
	const label = item => {
		if (item && typeof item === 'object') {
			return item.label ?? item.title ?? item.displayName ?? item.id ?? ''
		}
		const option = (column.selectionOptions ?? []).find(candidate => String(candidate.id) === String(item))
		return option ? option.label : String(item)
	}
	if (column.type === 'file') {
		return value.accessible === false ? t('tables', 'No access') : (value.name ?? '')
	}
	if (column.type === 'selection' && column.subtype === 'check') {
		return value === 'true' || value === true ? '✓' : ''
	}
	if (Array.isArray(value)) {
		return value.map(label).join(', ')
	}
	if (column.type === 'text' && column.subtype === 'link' && typeof value === 'string' && value.startsWith('{')) {
		try {
			const link = JSON.parse(value)
			return link.title ?? link.value ?? value
		} catch (e) {
			return value
		}
	}
	return label(value)
}

/**
 * Where a row of a list widget opens: the row on the current page of the application, which
 * shows it in the row modal.
 *
 * @param {{params: object}} route the current route
 * @param {number} rowId the row
 * @return {object} the route to push
 */
function openRowLocation(route, rowId) {
	const contextId = route.params.contextId
	const pageId = route.params.pageId
	if (pageId === undefined) {
		return { name: 'contextRow', params: { contextId, rowId } }
	}
	return { name: 'contextPageRow', params: { contextId, pageId, rowId } }
}

const CARD_IMAGE_SIZE = 512

/**
 * @param {object} row a row of the listing
 * @param {object|null} titleColumn the column of the title
 * @param {object|null} subtitleColumn the column of the subtitle
 * @return {{title: string, subtitle: string}} the text of a card
 */
function cardText(row, titleColumn, subtitleColumn) {
	return {
		title: titleColumn ? cellText(row, titleColumn) : '#' + row.id,
		subtitle: subtitleColumn ? cellText(row, subtitleColumn) : '',
	}
}

/**
 * @param {string|number|{id: number}|null} value the value of a file cell: its file id, or the
 * file as the rows listing describes it ({id, name, mimetype}, or {accessible: false} for a file the reader cannot open)
 * @return {string} the preview of the file, or an empty string when the cell holds no file id the reader can open
 */
function filePreviewUrl(value) {
	if (value?.accessible === false) {
		return ''
	}
	const fileId = value !== null && typeof value === 'object' ? value.id : value
	if (!/^\d+$/.test(String(fileId ?? ''))) {
		return ''
	}
	return generateUrl('/core/preview?fileId={fileId}&x={size}&y={size}&a=1', { fileId, size: CARD_IMAGE_SIZE })
}

/**
 * The title, subtitle and image of a card for a row, from the columns its settings name. The
 * title falls back to the column that names a row, see defaultTitleColumn. The image is the address in a link column, kept only
 * when it is an http(s) or a relative address, or the preview of the file in a file column.
 *
 * @param {object} row a row of the listing
 * @param {Array} columns the columns of the source
 * @param {{titleField: string, subtitleField: string, imageField: string}} settings the widget's settings
 * @return {{title: string, subtitle: string, image: string}} the card
 */
export function cardOf(row, columns, settings) {
	const named = name => chosenColumns(columns, name, 0)[0] ?? null
	const titleColumn = named(settings.titleField) ?? defaultTitleColumn(columns)
	const subtitleColumn = named(settings.subtitleField)
	const imageColumn = named(settings.imageField)
	const image = imageColumn ? cellText(row, imageColumn) : ''
	const rawImage = imageColumn ? (row.data ?? []).find(cell => cell.columnId === imageColumn.id)?.value : null
	if (imageColumn?.type === 'file') {
		return { ...cardText(row, titleColumn, subtitleColumn), image: filePreviewUrl(rawImage) }
	}
	let address = typeof rawImage === 'string' && rawImage.startsWith('{') ? '' : image
	if (typeof rawImage === 'string' && rawImage.startsWith('{')) {
		try {
			address = JSON.parse(rawImage).value ?? ''
		} catch (e) {
			address = ''
		}
	}
	return {
		...cardText(row, titleColumn, subtitleColumn),
		image: /^(https?:\/\/|\/)/.test(address) ? address : '',
	}
}

/**
 * Where a row of a list widget opens: its detail page when the application has one for the
 * row's table, otherwise the row on the current page.
 *
 * @param {object} route the current route
 * @param {{type: string, id: number}} target the table or view
 * @param {number} rowId the row
 * @param {((row: {isView: boolean, elementId: number, rowId: number}) => object|null)|null} rowLink the detail page route of a row, as the grid page provides it
 * @return {{location: object, isDetailPage: boolean}} the route to push, and whether it is a detail page
 */
export function rowDestination(route, target, rowId, rowLink = null) {
	const detail = rowLink?.({ isView: target.type === 'view', elementId: target.id, rowId }) ?? null
	return detail ? { location: detail, isDetailPage: true } : { location: openRowLocation(route, rowId), isDetailPage: false }
}

/**
 * The points of a map for rows with a latitude and a longitude column. A row without both, or
 * with a value outside the earth's range, has no point.
 *
 * @param {Array} rows rows of the listing
 * @param {Array} columns the columns of the source
 * @param {{latitudeField: string, longitudeField: string, titleField: string}} settings the widget's settings
 * @return {Array<{id: number, row: object, lat: number, lng: number, title: string}>} the points
 */
export function pointsOf(rows, columns, settings) {
	const named = name => chosenColumns(columns, name, 0)[0] ?? null
	const latColumn = named(settings.latitudeField)
	const lngColumn = named(settings.longitudeField)
	const titleColumn = named(settings.titleField) ?? columns.find(column => column !== latColumn && column !== lngColumn) ?? null
	if (!latColumn || !lngColumn) {
		return []
	}
	const number = (row, column) => {
		const value = (row.data ?? []).find(cell => cell.columnId === column.id)?.value
		return value === null || value === undefined || value === '' ? NaN : Number(value)
	}
	return rows.flatMap(row => {
		const lat = number(row, latColumn)
		const lng = number(row, lngColumn)
		if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) {
			return []
		}
		return [{ id: row.id, row, lat, lng, title: titleColumn ? cellText(row, titleColumn) || '#' + row.id : '#' + row.id }]
	})
}

/**
 * The rows listing filter for the points inside a map area, on two number columns.
 *
 * @param {{south: number, west: number, north: number, east: number}} area the visible area
 * @param {string} latitudeField the latitude column
 * @param {string} longitudeField the longitude column
 * @return {object} filter[field][operator]=value
 */
export function areaFilter(area, latitudeField, longitudeField) {
	const filter = {
		[latitudeField]: { 'is-greater-than-or-equal': String(area.south), 'is-lower-than-or-equal': String(area.north) },
	}
	// an area across the date line has its west east of its east; it is not narrowed on longitude
	if (area.west <= area.east && area.east - area.west < 360) {
		filter[longitudeField] = { 'is-greater-than-or-equal': String(area.west), 'is-lower-than-or-equal': String(area.east) }
	}
	return filter
}

/**
 * The rows listing filter for the rows whose relation column points at a row.
 *
 * @param {string} relationField the relation column, by technical name or id
 * @param {number} rowId the row they point at
 * @return {object} filter[field][is-equal]=rowId
 */
export function relatedFilter(relationField, rowId) {
	return { [relationField]: { 'is-equal': String(rowId) } }
}

/**
 * The relation column a widget names, by technical name or id.
 *
 * @param {Array} columns the columns of the source
 * @param {string} relationField technical name or id of the relation column
 * @return {object|null} the relation column, null when the source has none by that name
 */
export function relationColumnOf(columns, relationField) {
	const column = chosenColumns(columns, relationField, 0)[0] ?? null
	return column?.type === 'relation' ? column : null
}

/**
 * The ids of the rows a relation cell points at. A cell holds one row id, a row object with
 * an id, or a list of either.
 *
 * @param {{data: Array<{columnId: number, value: (number|string|object|Array|null)}>}} row the row that holds the cell
 * @param {{id: number}} column the relation column
 * @return {Array<number>} the row ids, without duplicates
 */
export function relationTargetsOf(row, column) {
	const value = (row.data ?? []).find(cell => cell.columnId === column.id)?.value
	const values = Array.isArray(value) ? value : [value]
	const ids = values
		.map(item => Number(item && typeof item === 'object' ? item.id : item))
		.filter(id => Number.isInteger(id) && id > 0)
	return [...new Set(ids)]
}

/**
 * Whether a relation column holds a list of targets instead of one.
 *
 * @param {{customSettings: (object|string|null)}} column the relation column
 * @return {boolean} true for a relation with several targets
 */
export function isMultiRelation(column) {
	let settings = column.customSettings ?? {}
	if (typeof settings === 'string') {
		try {
			settings = JSON.parse(settings) ?? {}
		} catch (e) {
			settings = {}
		}
	}
	return settings.relationMultipleItems === true
}

/**
 * The value a relation cell gets when one target is added to it or removed from it. A
 * relation with several targets keeps its other targets; one with a single target is
 * replaced, or cleared when its target is removed.
 *
 * @param {Array<number>} targets the row ids the cell points at now
 * @param {boolean} multiple whether the column holds several targets
 * @param {{add: (number|undefined), remove: (number|undefined)}} change the target to add or to remove
 * @return {Array<number>|number|null} the new cell value
 */
export function relationValueAfter(targets, multiple, { add, remove }) {
	if (!multiple) {
		if (add !== undefined) {
			return add
		}
		return targets.length === 1 && targets[0] === remove ? null : (targets[0] ?? null)
	}
	const next = targets.filter(id => id !== remove)
	if (add !== undefined && !next.includes(add)) {
		next.push(add)
	}
	return next
}

const GEOJSON_TYPES = ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon', 'GeometryCollection', 'Feature', 'FeatureCollection']

/**
 * The places of rows from a json column holding GeoJSON: a geometry, a feature or a feature
 * collection per cell. A cell that is empty, not JSON or of another type is left out.
 *
 * @param {Array} rows rows of the listing
 * @param {Array} columns the columns of the source
 * @param {{geojsonField: string, titleField: string}} settings the widget's settings
 * @return {Array<{id: number, row: object, geojson: object, title: string}>} one place per row with GeoJSON
 */
export function shapesOf(rows, columns, settings) {
	const named = name => chosenColumns(columns, name, 0)[0] ?? null
	const geojsonColumn = named(settings.geojsonField)
	if (!geojsonColumn) {
		return []
	}
	const titleColumn = named(settings.titleField) ?? columns.find(column => column !== geojsonColumn) ?? null
	return rows.flatMap(row => {
		let value = (row.data ?? []).find(cell => cell.columnId === geojsonColumn.id)?.value
		if (typeof value === 'string') {
			try {
				value = JSON.parse(value)
			} catch (e) {
				return []
			}
		}
		if (!value || typeof value !== 'object' || !GEOJSON_TYPES.includes(value.type)) {
			return []
		}
		return [{ id: row.id, row, geojson: value, title: titleColumn ? cellText(row, titleColumn) || '#' + row.id : '#' + row.id }]
	})
}

/**
 * Whether a failed request means the viewer may not read the source, or it is gone, rather
 * than that the read failed.
 *
 * @param {{response: {status: number}}|undefined} error the error of the request
 * @return {boolean} true for a 403 or 404 answer
 */
export function isAccessRefusal(error) {
	return [403, 404].includes(error?.response?.status)
}

/**
 * The rows a picker offers for pointing at the open row: not the rows already listed, and
 * for a relation with one target not the rows that already point somewhere, as picking one
 * would silently move it away from its current target.
 *
 * @param {Array} rows rows of the listing
 * @param {{id: number, customSettings: (object|string|null)}|null} column the relation column the pick writes
 * @param {Set<number>} listed ids of the rows already listed
 * @return {Array} the rows to offer
 */
export function pickableRows(rows, column, listed) {
	const single = column && !isMultiRelation(column)
	return rows.filter(row => !listed.has(row.id) && !(single && relationTargetsOf(row, column).length > 0))
}

/**
 * The tooltip of a place on the map: its title as text. Leaflet writes a string tooltip as
 * HTML, so the title is handed over as a text node.
 *
 * @param {string} title the title of the place
 * @param {Document} doc the document the node is made in
 * @return {() => Text} the tooltip content for Leaflet's bindTooltip
 */
export function tooltipOf(title, doc = document) {
	return () => doc.createTextNode(String(title ?? ''))
}
