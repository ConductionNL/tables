/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { type APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { createRandomUser, ocsRequest, type TestUser } from '../support/api'

// Acceptance path 3: a data model with relations both ways, a file column, rows named by
// uuid and a validated format travels out of one application and into a fresh one through
// the manifest, and comes back the same. Each test imports its own model under its own application name.

const API = '/ocs/v2.php/apps/tables/api/2'

const SPECS_SCHEMA = { type: 'object', required: ['size'], properties: { size: { type: 'integer' } } }

function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

async function data(request: APIRequestContext, user: TestUser, method: string, url: string, body?: Record<string, unknown>) {
	const res = await ocsRequest(request, user, { method, url: `${API}${url}${url.includes('?') ? '&' : '?'}format=json`, data: body })
	return (await res.json()).ocs.data
}

async function status(request: APIRequestContext, user: TestUser, method: string, url: string, body: Record<string, unknown>) {
	const res = await request.fetch(`${API}${url}?format=json`, {
		method,
		headers: { 'OCS-APIRequest': 'true', Authorization: basicAuth(user), 'Content-Type': 'application/json' },
		data: body,
	})
	return res.status()
}

function column(technicalName: string, title: string, type: string, settings: Record<string, unknown> = {}, relation?: Record<string, unknown>) {
	return { technicalName, title, type, subtype: type === 'text' ? 'line' : '', mandatory: false, description: '', settings, ...(relation ? { relation } : {}) }
}

// Products belong to a supplier, and a supplier names its preferred product: one relation
// each way. The slugs differ from the titles on purpose, so a slug derived from a title
// would show.
function model(name: string) {
	return {
		format: 'nextcloud-tables-application',
		formatVersion: 1,
		application: { slug: 'catalogue', name, icon: 'folder', description: 'Products and their suppliers' },
		tables: [
			{
				slug: 'goods',
				title: 'Products',
				emoji: null,
				description: '',
				columns: [
					column('name', 'Name', 'text', { textMaxLength: 120 }),
					column('specs', 'Specs', 'json', { jsonSchema: SPECS_SCHEMA }),
					column('photo', 'Photo', 'file', { acceptedMimeTypes: ['image/*'] }),
					column('supplier', 'Supplier', 'relation', {}, { type: 'table', target: { table: 'vendors' }, labelColumn: 'company' }),
				],
				views: [],
			},
			{
				slug: 'vendors',
				title: 'Suppliers',
				emoji: null,
				description: '',
				columns: [
					column('company', 'Company', 'text'),
					column('preferred', 'Preferred product', 'relation', {}, { type: 'table', target: { table: 'goods' }, labelColumn: 'name' }),
				],
				views: [],
			},
		],
		dependencies: [],
		nodes: [
			{ type: 'table', table: 'goods', permissions: 31 },
			{ type: 'table', table: 'vendors', permissions: 31 },
		],
		pages: [{ slug: 'home', type: 'grid', title: 'Home', icon: 'home', description: null, widgets: [] }],
		menu: [],
		links: [],
	}
}

type Manifest = ReturnType<typeof model>

function columnsOf(manifest: Manifest, slug: string) {
	const table = manifest.tables.find(t => t.slug === slug)
	return Object.fromEntries((table?.columns ?? []).map(c => [c.technicalName, c]))
}

async function importNew(request: APIRequestContext, user: TestUser, manifest: Manifest) {
	return data(request, user, 'POST', '/manifest/import', { manifest })
}

test.describe('Acceptance path 3: a data model exported and imported', () => {
	test('The model survives the round trip into a fresh application', async ({ userPage: { page, user } }) => {
		const first = await importNew(page.request, user, model('path3 source'))
		const exported: Manifest = await data(page.request, user, 'GET', `/applications/${first.context}/manifest`)

		expect(exported.tables.map(t => t.slug)).toEqual(['goods', 'vendors'])
		expect(columnsOf(exported, 'goods').specs.settings).toEqual({ jsonSchema: SPECS_SCHEMA })
		expect(columnsOf(exported, 'goods').photo.settings).toEqual({ acceptedMimeTypes: ['image/*'] })
		expect(columnsOf(exported, 'goods').supplier.relation).toEqual({ type: 'table', target: { table: 'vendors' }, labelColumn: 'company' })
		expect(columnsOf(exported, 'vendors').preferred.relation).toEqual({ type: 'table', target: { table: 'goods' }, labelColumn: 'name' })

		exported.application.name = 'path3 copy'
		const copy = await importNew(page.request, user, exported)
		expect(copy.context).not.toBe(first.context)
		expect(Object.keys(copy.tables)).toEqual(['goods', 'vendors'])
		expect(copy.tables.goods).not.toBe(first.tables.goods)

		const again: Manifest = await data(page.request, user, 'GET', `/applications/${copy.context}/manifest`)
		expect(again.tables).toEqual(exported.tables)

		// The relations of the copy point at the copy's own tables
		const copiedColumns = await data(page.request, user, 'GET', `/columns/table/${copy.tables.goods}`)
		const supplier = copiedColumns.find((c: { title: string }) => c.title === 'Supplier')
		expect(supplier.customSettings.targetId).toBe(copy.tables.vendors)
		const copiedVendorColumns = await data(page.request, user, 'GET', `/columns/table/${copy.tables.vendors}`)
		const preferred = copiedVendorColumns.find((c: { title: string }) => c.title === 'Preferred product')
		expect(preferred.customSettings.targetId).toBe(copy.tables.goods)
	})

	test('Rows travel by their uuids and their relations follow them into a copy', async ({ userPage: { page, user } }) => {
		// Fresh uuids per run, so the first import keeps them
		const chair = crypto.randomUUID()
		const acme = crypto.randomUUID()
		const manifest = {
			...model('path3 uuids'),
			rows: {
				goods: [{ uuid: chair, cells: { name: 'Chair', supplier: acme } }],
				vendors: [{ uuid: acme, cells: { company: 'Acme', preferred: chair } }],
			},
		}
		const first = await importNew(page.request, user, manifest)
		const exported = await data(page.request, user, 'GET', `/applications/${first.context}/manifest?rows[]=goods&rows[]=vendors`)
		expect(exported.rows).toEqual(manifest.rows)

		// A copy in another application gets rows of its own, and its relations point at them
		exported.application.name = 'path3 uuids copy'
		const copy = await importNew(page.request, user, exported)
		const again = await data(page.request, user, 'GET', `/applications/${copy.context}/manifest?rows[]=goods&rows[]=vendors`)
		const [product] = again.rows.goods
		const [vendor] = again.rows.vendors
		expect([product.uuid, vendor.uuid]).not.toContain(chair)
		expect([product.uuid, vendor.uuid]).not.toContain(acme)
		expect(product.cells).toEqual({ name: 'Chair', supplier: vendor.uuid })
		expect(vendor.cells).toEqual({ company: 'Acme', preferred: product.uuid })
	})

	test('Importing the same manifest again changes nothing and adds no table', async ({ userPage: { page, user } }) => {
		const manifest = model('path3 again')
		const imported = await importNew(page.request, user, manifest)
		const exported: Manifest = await data(page.request, user, 'GET', `/applications/${imported.context}/manifest`)

		const plan = await data(page.request, user, 'POST', `/applications/${imported.context}/manifest/preview`, { manifest })
		expect(plan.tables.map((t: { slug: string, action: string }) => [t.slug, t.action])).toEqual([['goods', 'keep'], ['vendors', 'keep']])

		const result = await data(page.request, user, 'POST', `/applications/${imported.context}/manifest/import`, { manifest })
		expect(result.tables).toEqual(imported.tables)
		// The columns, pages and everything else the manifest carries are as they were
		expect(await data(page.request, user, 'GET', `/applications/${imported.context}/manifest`)).toEqual(exported)
	})

	test('The imported json column checks its cells against the schema', async ({ userPage: { page, user } }) => {
		const imported = await importNew(page.request, user, model('path3 format'))
		const columns = await data(page.request, user, 'GET', `/columns/table/${imported.tables.goods}`)
		const specs = columns.find((c: { title: string }) => c.title === 'Specs').id
		const rows = `/tables/${imported.tables.goods}/rows`

		expect(await status(page.request, user, 'POST', rows, { data: { [specs]: '{"size":3}' } })).toBe(200)
		expect(await status(page.request, user, 'POST', rows, { data: { [specs]: '{"size":"big"}' } })).toBe(400)
		expect(await status(page.request, user, 'POST', rows, { data: { [specs]: '{}' } })).toBe(400)
	})

	test('A reader of the application can neither preview nor import into it', async ({ userPage: { page, user }, request }) => {
		const reader = await createRandomUser(request)
		const manifest = model('path3 reader')
		const imported = await importNew(page.request, user, manifest)
		await ocsRequest(page.request, user, {
			method: 'POST',
			url: '/index.php/apps/tables/api/1/shares',
			data: { nodeId: imported.context, nodeType: 'context', receiver: reader.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
		})

		// A fresh request context: the owner's page would send the owner's session cookie
		expect(await status(request, reader, 'GET', `/applications/${imported.context}/manifest`, {})).toBe(403)
		expect(await status(request, reader, 'POST', `/applications/${imported.context}/manifest/preview`, { manifest })).toBe(403)
		expect(await status(request, reader, 'POST', `/applications/${imported.context}/manifest/import`, { manifest })).toBe(403)
	})
})
