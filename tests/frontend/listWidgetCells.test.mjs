/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'

// generateUrl reads the web root from the page
globalThis.window = { location: { protocol: 'https:', host: 'cloud.example' }, _oc_webroot: '' }
const {
	areaFilter,
	cardOf,
	cellText,
	chosenColumns,
	isAccessRefusal,
	isMultiRelation,
	pickableRows,
	pointsOf,
	relatedFilter,
	relationColumnOf,
	relationTargetsOf,
	relationValueAfter,
	rowDestination,
	shapesOf,
	tooltipOf,
} = await import('../../src/modules/grid/widgets/listWidgetCells.js')

const name = { id: 1, technicalName: 'name', title: 'Name', type: 'text', subtype: 'line' }
const status = { id: 2, technicalName: 'status', title: 'Status', type: 'selection', subtype: '', selectionOptions: [{ id: 0, label: 'Open' }, { id: 1, label: 'Closed' }] }
const done = { id: 3, technicalName: 'done', type: 'selection', subtype: 'check' }
const tags = { id: 4, technicalName: 'tags', type: 'selection', subtype: 'multi', selectionOptions: [{ id: 5, label: 'Red' }, { id: 6, label: 'Blue' }] }
const photo = { id: 5, technicalName: 'photo', type: 'file' }
const link = { id: 6, technicalName: 'site', type: 'text', subtype: 'link' }
const lat = { id: 7, technicalName: 'lat', type: 'number' }
const lng = { id: 8, technicalName: 'lng', type: 'number' }
const area = { id: 9, technicalName: 'area', type: 'json' }
const owner = { id: 10, technicalName: 'owner', type: 'usergroup' }
const parent = { id: 11, technicalName: 'parent', type: 'relation', tableId: 3, customSettings: '{"relationMultipleItems":true}' }
const columns = [status, name, done, tags, photo, link, lat, lng, area, owner, parent]
const row = (id, cells) => ({ id, data: Object.entries(cells).map(([columnId, value]) => ({ columnId: Number(columnId), value })) })

describe('chosenColumns', () => {
	it('keeps the order of the names, by technical name or id, and leaves out names the viewer cannot read', () => {
		assert.deepEqual(chosenColumns(columns, 'tags, 1,secret', 3), [tags, name])
	})

	it('falls back to the first few columns with the title column first', () => {
		assert.deepEqual(chosenColumns(columns, '', 3), [name, status, done])
		assert.deepEqual(chosenColumns(columns, null, 0), [])
	})
})

describe('cellText', () => {
	it('shows the label of a selection option and of each option in a list', () => {
		assert.equal(cellText(row(1, { 2: 1 }), status), 'Closed')
		assert.equal(cellText(row(1, { 4: [5, 6] }), tags), 'Red, Blue')
		assert.equal(cellText(row(1, { 2: 9 }), status), '9')
	})

	it('shows a check for a ticked check column and nothing otherwise', () => {
		assert.equal(cellText(row(1, { 3: 'true' }), done), '✓')
		assert.equal(cellText(row(1, { 3: true }), done), '✓')
		assert.equal(cellText(row(1, { 3: 'false' }), done), '')
	})

	it('shows a file by name, and No access for a file the reader may not see', () => {
		assert.equal(cellText(row(1, { 5: { id: 4, name: 'a.png' } }), photo), 'a.png')
		assert.equal(cellText(row(1, { 5: { id: 4, accessible: false } }), photo), 'No access')
	})

	it('shows the title of a link kept as JSON, and the text of one that is not JSON', () => {
		assert.equal(cellText(row(1, { 6: '{"title":"Docs","value":"https://example.org"}' }), link), 'Docs')
		assert.equal(cellText(row(1, { 6: '{"value":"https://example.org"}' }), link), 'https://example.org')
		assert.equal(cellText(row(1, { 6: '{broken' }), link), '{broken')
	})

	it('shows people and rows by their display name or label, and an empty cell as nothing', () => {
		assert.equal(cellText(row(1, { 10: [{ id: 'anna', displayName: 'Anna' }] }), owner), 'Anna')
		assert.equal(cellText(row(1, { 1: null }), name), '')
		assert.equal(cellText(row(1, {}), name), '')
	})
})

describe('cardOf', () => {
	it('uses the named columns, and the title column without a title name', () => {
		const card = cardOf(row(7, { 1: 'Lamp', 2: 0 }), columns, { subtitleField: 'status' })
		assert.deepEqual(card, { title: 'Lamp', subtitle: 'Open', image: '' })
	})

	it('shows the preview of a file column, only for a numeric file id', () => {
		assert.equal(cardOf(row(7, { 5: { id: 42, name: 'a.png' } }), columns, { imageField: 'photo' }).image, '/index.php/core/preview?fileId=42&x=512&y=512&a=1')
		assert.equal(cardOf(row(7, { 5: { id: '4/../x' } }), columns, { imageField: 'photo' }).image, '')
		assert.equal(cardOf(row(7, { 5: null }), columns, { imageField: 'photo' }).image, '')
	})

	it('shows no image for a file the reader cannot open', () => {
		assert.equal(cardOf(row(7, { 5: { accessible: false } }), columns, { imageField: 'photo' }).image, '')
		assert.equal(cardOf(row(7, { 5: { id: 4, accessible: false } }), columns, { imageField: 'photo' }).image, '')
	})

	it('keeps an http(s) or relative address from a link column and drops any other', () => {
		const image = value => cardOf(row(7, { 6: value }), columns, { imageField: 'site' }).image
		assert.equal(image('https://example.org/a.png'), 'https://example.org/a.png')
		assert.equal(image('{"title":"Logo","value":"/apps/theming/logo"}'), '/apps/theming/logo')
		assert.equal(image('javascript:alert(1)'), '')
		assert.equal(image('{"value":"data:image/png;base64,AA"}'), '')
		assert.equal(image('{broken'), '')
	})
})

describe('rowDestination', () => {
	const route = { params: { contextId: 4, pageId: 9 } }

	it('opens the detail page of the row\'s table when the application has one', () => {
		const rowLink = ({ isView, elementId, rowId }) => ({ name: 'detail', params: { isView, elementId, rowId } })
		assert.deepEqual(rowDestination(route, { type: 'view', id: 2 }, 12, rowLink), {
			location: { name: 'detail', params: { isView: true, elementId: 2, rowId: 12 } },
			isDetailPage: true,
		})
	})

	it('opens the row on the current page otherwise', () => {
		assert.deepEqual(rowDestination(route, { type: 'table', id: 2 }, 12, () => null), {
			location: { name: 'contextPageRow', params: { contextId: 4, pageId: 9, rowId: 12 } },
			isDetailPage: false,
		})
		assert.deepEqual(rowDestination({ params: { contextId: 4 } }, { type: 'table', id: 2 }, 12).location, { name: 'contextRow', params: { contextId: 4, rowId: 12 } })
	})
})

describe('pointsOf and areaFilter', () => {
	it('gives a point for each row with both coordinates in range', () => {
		const rows = [row(1, { 1: 'A', 7: '52.1', 8: '5.1' }), row(2, { 7: 95, 8: 5 }), row(3, { 7: '', 8: 5 }), row(4, { 7: 0, 8: 0 })]
		assert.deepEqual(pointsOf(rows, columns, { latitudeField: 'lat', longitudeField: 'lng', titleField: 'name' }).map(point => [point.id, point.lat, point.lng, point.title]), [
			[1, 52.1, 5.1, 'A'],
			[4, 0, 0, '#4'],
		])
		assert.deepEqual(pointsOf(rows, columns, { latitudeField: 'lat' }), [])
	})

	it('narrows on longitude only for an area that does not cross the date line', () => {
		assert.deepEqual(areaFilter({ south: 50, west: 3, north: 53, east: 7 }, 'lat', 'lng'), {
			lat: { 'is-greater-than-or-equal': '50', 'is-lower-than-or-equal': '53' },
			lng: { 'is-greater-than-or-equal': '3', 'is-lower-than-or-equal': '7' },
		})
		assert.deepEqual(Object.keys(areaFilter({ south: 0, west: 170, north: 10, east: -170 }, 'lat', 'lng')), ['lat'])
	})
})

describe('shapesOf', () => {
	it('keeps GeoJSON cells, as text or object, and leaves out other values', () => {
		const rows = [
			row(1, { 1: 'Park', 9: '{"type":"Polygon","coordinates":[]}' }),
			row(2, { 9: { type: 'Point', coordinates: [5, 52] } }),
			row(3, { 9: '{"type":"Circle"}' }),
			row(4, { 9: 'not json' }),
			row(5, {}),
		]
		assert.deepEqual(shapesOf(rows, columns, { geojsonField: 'area', titleField: 'name' }).map(shape => [shape.id, shape.geojson.type, shape.title]), [
			[1, 'Polygon', 'Park'],
			[2, 'Point', '#2'],
		])
		assert.deepEqual(shapesOf(rows, columns, {}), [])
	})
})

describe('relations', () => {
	it('filters on the rows that point at a row, and finds only a relation column', () => {
		assert.deepEqual(relatedFilter('parent', 12), { parent: { 'is-equal': '12' } })
		assert.equal(relationColumnOf(columns, 'parent'), parent)
		assert.equal(relationColumnOf(columns, 'name'), null)
	})

	it('reads the targets of a cell holding an id, a row or a list of either', () => {
		assert.deepEqual(relationTargetsOf(row(1, { 11: 5 }), parent), [5])
		assert.deepEqual(relationTargetsOf(row(1, { 11: [{ id: 5 }, '6', 5, 0, 'x'] }), parent), [5, 6])
		assert.deepEqual(relationTargetsOf(row(1, { 11: null }), parent), [])
	})

	it('knows a relation with several targets from its settings, as object or text', () => {
		assert.equal(isMultiRelation(parent), true)
		assert.equal(isMultiRelation({ customSettings: { relationMultipleItems: true } }), true)
		assert.equal(isMultiRelation({ customSettings: '{broken' }), false)
		assert.equal(isMultiRelation({}), false)
	})

	it('adds or removes one target and keeps the others', () => {
		assert.deepEqual(relationValueAfter([1, 2], true, { add: 3 }), [1, 2, 3])
		assert.deepEqual(relationValueAfter([1, 2], true, { add: 2 }), [1, 2])
		assert.deepEqual(relationValueAfter([1, 2], true, { remove: 1 }), [2])
	})

	it('replaces or clears the target of a relation with one target', () => {
		assert.equal(relationValueAfter([1], false, { add: 3 }), 3)
		assert.equal(relationValueAfter([1], false, { remove: 1 }), null)
		assert.equal(relationValueAfter([1], false, { remove: 2 }), 1)
		assert.equal(relationValueAfter([], false, { remove: 2 }), null)
	})
})

describe('isAccessRefusal', () => {
	it('is true only for a 403 or 404 answer', () => {
		assert.equal(isAccessRefusal({ response: { status: 403 } }), true)
		assert.equal(isAccessRefusal({ response: { status: 404 } }), true)
		assert.equal(isAccessRefusal({ response: { status: 500 } }), false)
		assert.equal(isAccessRefusal(new Error('Network Error')), false)
		assert.equal(isAccessRefusal(undefined), false)
	})
})

describe('pickableRows', () => {
	const single = { ...parent, customSettings: '{}' }
	const rows = [row(1, { 11: null }), row(2, { 11: 7 }), row(3, {}), row(4, { 11: [] })]

	it('leaves out listed rows and, for a relation with one target, rows that point somewhere', () => {
		assert.deepEqual(pickableRows(rows, single, new Set([3])).map(item => item.id), [1, 4])
	})

	it('offers rows that point somewhere for a relation with several targets', () => {
		assert.deepEqual(pickableRows(rows, parent, new Set([3])).map(item => item.id), [1, 2, 4])
	})
})

describe('the tooltip of a place on the map', () => {
	it('is the title as a text node, so markup in a cell is shown as text', () => {
		const doc = { createTextNode: text => ({ nodeType: 3, textContent: text }) }
		const content = tooltipOf('<b>Depot</b>', doc)
		assert.equal(typeof content, 'function')
		assert.deepEqual(content(), { nodeType: 3, textContent: '<b>Depot</b>' })
	})
})
