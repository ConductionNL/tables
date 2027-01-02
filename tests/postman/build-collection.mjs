/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Writes tables-app-builder.postman_collection.json from the journeys below.
// Run `node tests/postman/build-collection.mjs` after changing a journey.

import { writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const API = '{{baseUrl}}/ocs/v2.php/apps/tables/api/2'
const APP = '{{baseUrl}}/index.php/apps/tables'

// Shared by every test script: reading the OCS answer and setting variables.
const HELPERS = `
const json = (() => { try { return pm.response.json() } catch (e) { return undefined } })();
const res = json && json.ocs ? json.ocs.data : json;
const set = (key, value) => pm.collectionVariables.set(key, typeof value === 'string' ? value : JSON.stringify(value));
const get = (key) => { const value = pm.collectionVariables.get(key); try { return JSON.parse(value) } catch (e) { return value } };
const useCase = (key) => { const value = pm.iterationData.get(key); if (typeof value !== 'string') { return value } try { return JSON.parse(value) } catch (e) { return value } };
const status = (code) => pm.test('answers ' + code, () => pm.response.to.have.status(code));
const refused = (codes) => pm.test('is refused with ' + codes.join(' or '), () => pm.expect(codes).to.include(pm.response.code));
const message = () => (res && res.message) || (json && json.ocs && json.ocs.meta && json.ocs.meta.message) || '';
const hasMessage = () => pm.test('the refusal carries a message', () => pm.expect(message(), JSON.stringify(json)).to.be.a('string').and.not.empty);
`

const PRE_HELPERS = `
const get = (key) => { const value = pm.collectionVariables.get(key); try { return JSON.parse(value) } catch (e) { return value } };
const useCase = (key) => { const value = pm.iterationData.get(key); if (typeof value !== 'string') { return value } try { return JSON.parse(value) } catch (e) { return value } };
const send = (value) => pm.variables.set('payload', JSON.stringify(value));
`

function lines(code) {
	return code.trim().split('\n')
}

function auth(role) {
	if (role === null) {
		return { type: 'noauth' }
	}
	return {
		type: 'basic',
		basic: [
			{ key: 'username', value: `{{${role}User}}`, type: 'string' },
			{ key: 'password', value: `{{${role}Token}}`, type: 'string' },
		],
	}
}

/**
 * One request of a journey.
 *
 * @param {string} name what the step does, as a sentence
 * @param {string|null} role builder, user, reader, outsider, or null for no sign-in
 * @param {string} method HTTP method
 * @param {string} url full URL with variables
 * @param {object} options body (an object, or 'payload' when the pre-request script builds it), formdata, pre and test scripts
 */
function step(name, role, method, url, { body, formdata, pre, test } = {}) {
	const request = {
		method,
		auth: auth(role),
		header: [
			{ key: 'OCS-APIRequest', value: 'true' },
			{ key: 'Accept', value: 'application/json' },
		],
		url,
	}
	if (body !== undefined) {
		request.header.push({ key: 'Content-Type', value: 'application/json' })
		request.body = {
			mode: 'raw',
			raw: body === 'payload' ? '{{payload}}' : JSON.stringify(body, null, '\t'),
		}
	}
	if (formdata !== undefined) {
		request.body = { mode: 'formdata', formdata }
	}
	const event = []
	if (pre) {
		event.push({ listen: 'prerequest', script: { type: 'text/javascript', exec: lines(PRE_HELPERS + pre) } })
	}
	event.push({ listen: 'test', script: { type: 'text/javascript', exec: lines(HELPERS + (test ?? '')) } })
	return { name, event, request, protocolProfileBehavior: { disableCookies: true } }
}

function whoami(role, extraPre = '') {
	return step(`Signed in as the ${role}`, role, 'GET', '{{baseUrl}}/ocs/v2.php/cloud/user?format=json', {
		pre: extraPre || undefined,
		test: `
status(200);
pm.test('the ${role} is the one signed in', () => pm.expect(res.id).to.eql(pm.variables.get('${role}User')));
`,
	})
}

function folder(name, description, item) {
	return { name, description, item }
}

// Every write route of an application whose path starts with its id: [method, path after the
// application prefix, whether the deprecated api/2/contexts form exists too]. A reader's own
// filter and preferences are left out, since a reader may write those.
const READER_WRITES = [
	['PUT', '/{appId}', true],
	['DELETE', '/{appId}', true],
	['PUT', '/{appId}/transfer', true],
	['POST', '/{appId}/scheme/import', true],
	['POST', '/{appId}/scheme/preview-changes', true],
	['POST', '/{appId}/pages', true],
	['PUT', '/{appId}/pages/{startPageId}', true],
	['PATCH', '/{appId}/pages/{startPageId}', true],
	['DELETE', '/{appId}/pages/{overviewPageId}', true],
	['POST', '/{appId}/menu', true],
	['PUT', '/{appId}/menu/order', true],
	['PATCH', '/{appId}/menu/{itemId}', true],
	['DELETE', '/{appId}/menu/{itemId}', true],
	['PUT', '/{appId}/menu/{itemId}/groups', false],
	['POST', '/{appId}/archive/import', false],
	['POST', '/{appId}/manifest/preview', false],
	['POST', '/{appId}/manifest/import', false],
	['POST', '/{appId}/templates', false],
	['PUT', '/{appId}/settings/schema', false],
	['PUT', '/{appId}/settings/values', false],
	['PUT', '/{appId}/pages/{startPageId}/groups', false],
	['PUT', '/{appId}/pages/{startPageId}/widgets/{widgetId}/groups', false],
	['POST', '/{appId}/detail-pages', false],
	['POST', '/{appId}/form-pages', false],
	['POST', '/{appId}/list-pages', false],
	['POST', '/{appId}/roadmap-pages', false],
	['PUT', '/{appId}/pages/{startPageId}/sidebar', false],
	['PUT', '/{appId}/pages/{startPageId}/list', false],
	['POST', '/{appId}/pages/{startPageId}/share', false],
	['DELETE', '/{appId}/pages/{startPageId}/shares/{shareId}', false],
]

const journeys = []

journeys.push(folder('1 Builder creates the application from the example', 'The builder picks the example of the use case, names the new application and finds its tables, pages and example rows.', [
	whoami('builder', `
const runId = Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
pm.collectionVariables.clear();
pm.collectionVariables.set('runId', runId);
pm.collectionVariables.set('appName', 'Journey ' + runId + ' ' + useCase('templateName'));
`),
	step('The examples are offered', 'builder', 'GET', `${API}/application-templates?format=json`, {
		test: `
status(200);
pm.test('the example of this use case is listed', () => pm.expect(res.map(t => t.slug)).to.include(useCase('template')));
`,
	}),
	step('Creating from an unknown example is refused', 'builder', 'POST', `${API}/application-templates/no-such-example?format=json`, {
		body: { name: 'Nothing' },
		test: `
refused([400, 404]);
hasMessage();
`,
	}),
	step('Creating from an example needs a signed in user', null, 'POST', `${API}/application-templates/{{template}}?format=json`, {
		body: { name: 'Nobody' },
		test: `
pm.test('a call without sign-in answers 401', () => pm.expect(pm.response.code).to.eql(401));
`,
	}),
	step('Reading the applications needs a signed in user', null, 'GET', `${API}/applications?format=json`, {
		test: `
refused([401]);
`,
	}),
	step('Create the application from the example with its own name', 'builder', 'POST', `${API}/application-templates/{{template}}?format=json`, {
		body: { name: '{{appName}}' },
		test: `
status(200);
pm.test('the answer names the new application', () => pm.expect(res.context).to.be.a('number'));
set('appId', String(res.context));
`,
	}),
	step('The application has the name, the tables and the pages of the example', 'builder', 'GET', `${API}/applications/{{appId}}?format=json`, {
		test: `
status(200);
pm.test('it carries the name the builder gave', () => pm.expect(res.name).to.eql(pm.collectionVariables.get('appName')));
const pages = Object.values(res.pages || {});
pm.test('it has the pages of the example', () => pm.expect(pages.length).to.eql(useCase('pageCount')));
const nodes = Object.values(res.nodes || {});
pm.test('it holds two tables', () => pm.expect(nodes.filter(n => (n.node_type ?? n.nodeType) === 0).length).to.eql(2));
set('appNodes', nodes);
set('appPages', pages);
`,
	}),
	step('The tables of the application are found by their names', 'builder', 'GET', `${API}/tables?format=json`, {
		test: `
status(200);
const nodes = get('appNodes');
const ids = nodes.filter(n => (n.node_type ?? n.nodeType) === 0).map(n => n.node_id ?? n.nodeId);
const tables = res.filter(t => ids.includes(t.id));
pm.test('both tables of the application are listed', () => pm.expect(tables.length).to.eql(2));
const main = tables.find(t => t.title === useCase('mainTableTitle'));
const lookup = tables.find(t => t.title === useCase('lookupTableTitle'));
pm.test('the main table is there', () => pm.expect(main, JSON.stringify(tables.map(t => [t.id, t.title, t.technicalName]))).to.be.an('object'));
pm.test('the lookup table is there', () => pm.expect(lookup).to.be.an('object'));
set('mainTableId', String(main.id));
set('lookupTableId', String(lookup.id));
const rel = (id) => nodes.find(n => (n.node_id ?? n.nodeId) === id && (n.node_type ?? n.nodeType) === 0);
set('mainNodeRelId', String(rel(main.id).id));
set('lookupNodeRelId', String(rel(lookup.id).id));
`,
	}),
	step('The example ships its lookup rows', 'builder', 'GET', `${API}/tables/{{lookupTableId}}/rows?format=json&shape=object&limit=100`, {
		test: `
status(200);
pm.test('a new application from the example holds the shipped rows of ' + useCase('lookupTable'), () => pm.expect(res.total).to.eql(useCase('shippedLookupRows')));
`,
	}),
	step('The example ships its main rows', 'builder', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object&limit=100`, {
		test: `
status(200);
pm.test('a new application from the example holds the shipped rows of ' + useCase('mainTable'), () => pm.expect(res.total).to.eql(useCase('shippedMainRows')));
`,
	}),
]))

journeys.push(folder('2 Builder checks and extends the data model', 'The builder reads the columns, adds, changes and removes a column, and adds a lookup row the user will link to.', [
	whoami('builder'),
	step('The main table has the columns of the example by technical name', 'builder', 'GET', `${API}/columns/table/{{mainTableId}}?format=json`, {
		test: `
status(200);
const names = res.map(c => c.technicalName);
pm.test('every column of the example is there', () => pm.expect(names).to.include.members(useCase('mainColumns')));
const relation = res.find(c => c.technicalName === useCase('relationColumn'));
set('relationColumnId', String(relation.id));
set('mainColumnIds', Object.fromEntries(res.map(c => [c.technicalName, c.id])));
`,
	}),
	step('Add a text column', 'builder', 'POST', `${API}/columns/text?format=json`, {
		body: { baseNodeId: '{{mainTableId}}', baseNodeType: 'table', title: 'Journey note', subtype: 'line', mandatory: false },
		test: `
status(200);
pm.test('the column is created on the main table', () => pm.expect(res.tableId).to.eql(Number(pm.collectionVariables.get('mainTableId'))));
set('noteColumnId', String(res.id));
`,
	}),
	step('A column without a title is refused', 'builder', 'POST', `${API}/columns/text?format=json`, {
		body: { baseNodeId: '{{mainTableId}}', baseNodeType: 'table', title: '', subtype: 'line' },
		test: `
refused([400]);
hasMessage();
`,
	}),
	step('Change the text column', 'builder', 'PUT', `${API}/columns/text/{{noteColumnId}}?format=json`, {
		body: { title: 'Journey remark' },
		test: `
status(200);
pm.test('the new title is kept', () => pm.expect(res.title).to.eql('Journey remark'));
`,
	}),
	step('Remove the text column', 'builder', 'DELETE', `${API}/columns/{{noteColumnId}}?format=json`, {
		test: `
pm.test('deleting a column answers 200', () => pm.response.to.have.status(200));
`,
	}),
	step('The removed column is gone', 'builder', 'GET', `${API}/columns/table/{{mainTableId}}?format=json`, {
		test: `
status(200);
pm.test('the removed column is no longer listed', () => pm.expect(res.map(c => c.id)).to.not.include(Number(pm.collectionVariables.get('noteColumnId'))));
`,
	}),
	step('Add a lookup row the user can link to', 'builder', 'POST', `${API}/tables/{{lookupTableId}}/rows?format=json&shape=object`, {
		pre: `send({ data: Object.assign({}, useCase('lookupRow'), { name: 'Journey ' + get('runId') }) });`,
		body: 'payload',
		test: `
status(200);
const id = res['@self'] ? res['@self'].id : res.id;
pm.test('the row has an id', () => pm.expect(id).to.be.a('number'));
set('lookupRowId', String(id));
`,
	}),
	step('A lookup row with a value outside its column limits is refused', 'builder', 'POST', `${API}/tables/{{lookupTableId}}/rows?format=json&shape=object`, {
		pre: `send({ data: useCase('badLookupRow') });`,
		body: 'payload',
		test: `
refused([400]);
hasMessage();
`,
	}),
]))

journeys.push(folder('3 Builder designs pages and widgets', 'The builder reads the pages of the example, adds a page with widgets, limits it to a group, and is refused an incomplete widget.', [
	whoami('builder'),
	step('The start page holds the widgets of the example', 'builder', 'GET', `${API}/applications/{{appId}}/pages/{{startPage}}?format=json`, {
		test: `
status(200);
const types = (res.widgets || []).map(w => w.type);
pm.test('the widgets of the example are on it', () => pm.expect(types).to.include.members(useCase('startWidgets')));
set('startPageId', String(res.id));
`,
	}),
	step('The detail page shows rows of the main table', 'builder', 'GET', `${API}/applications/{{appId}}/pages/{{detailPage}}?format=json`, {
		test: `
status(200);
pm.test('it is a detail page', () => pm.expect(res.pageType).to.eql('detail'));
pm.test('it is bound to the main table', () => pm.expect(res.nodeRelId).to.eql(Number(pm.collectionVariables.get('mainNodeRelId'))));
set('detailPageId', String(res.id));
`,
	}),
	step('The form page asks its steps', 'builder', 'GET', `${API}/applications/{{appId}}/pages/{{formPage}}?format=json`, {
		test: `
status(200);
pm.test('it is a form page', () => pm.expect(res.pageType).to.eql('form'));
pm.test('it has the steps of the example', () => pm.expect(res.form.steps.length).to.eql(useCase('formSteps')));
set('formPageId', String(res.id));
`,
	}),
	step('Add a page', 'builder', 'POST', `${API}/applications/{{appId}}/pages?format=json`, {
		body: { title: 'Journey overview', slug: 'journey_overview' },
		test: `
status(200);
set('overviewPageId', String(res.id));
set('overviewVersion', String(res.version ?? 0));
`,
	}),
	step('Put a header, a count, a chart and a list on the page', 'builder', 'PATCH', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		pre: `
const rel = Number(get('mainNodeRelId'));
send({
	version: Number(get('overviewVersion')),
	widgets: [
		{ type: 'header', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2, settings: { color: 'primary', heading: 'Overview', subheading: 'Every row at a glance.', textAlign: 'start' } },
		{ type: 'stat', gridX: 0, gridY: 2, gridWidth: 4, gridHeight: 2, title: 'All rows', source: { nodeRelId: rel }, settings: { aggregate: 'count', field: '', filter: [], pageFilter: 'ignore' } },
		{ type: 'chart', gridX: 4, gridY: 2, gridWidth: 8, gridHeight: 5, title: 'Rows per group', source: { nodeRelId: rel }, settings: { aggregate: 'count', bucket: 'none', chartType: 'bar', field: '', filter: [], groupBy: useCase('groupColumn'), pageFilter: 'ignore' } },
		{ type: 'data', gridX: 0, gridY: 7, gridWidth: 12, gridHeight: 8, title: 'Rows', source: { nodeRelId: rel }, settings: { pageSize: '50', titleField: '' } },
	],
});
`,
		body: 'payload',
		test: `
status(200);
pm.test('the four widgets are saved', () => pm.expect((res.widgets || []).length).to.eql(4));
set('overviewVersion', String(res.version ?? 0));
`,
	}),
	step('A map without its coordinate columns is refused, naming the setting', 'builder', 'PATCH', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		pre: `
send({
	version: Number(get('overviewVersion')),
	widgets: [{ type: 'map', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 4, title: 'Places', source: { nodeRelId: Number(get('mainNodeRelId')) }, settings: {} }],
});
`,
		body: 'payload',
		test: `
refused([400]);
pm.test('the message names the missing setting', () => pm.expect(res.message).to.match(/latitude/i));
`,
	}),
	step('The page still holds its four widgets', 'builder', 'GET', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		test: `
status(200);
pm.test('a refused save changed nothing', () => pm.expect((res.widgets || []).length).to.eql(4));
`,
	}),
	step('Limit the page to the group of the user', 'builder', 'PUT', `${API}/applications/{{appId}}/pages/{{overviewPageId}}/groups?format=json`, {
		body: { groups: ['{{userGroup}}'] },
		test: `
status(200);
`,
	}),
	step('Limiting a page to a group that does not exist is refused', 'builder', 'PUT', `${API}/applications/{{appId}}/pages/{{overviewPageId}}/groups?format=json`, {
		body: { groups: ['no-such-group-{{runId}}'] },
		test: `
refused([400, 404]);
hasMessage();
`,
	}),
	step('A count over a column of another table is refused', 'builder', 'PATCH', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		pre: `
send({
	version: Number(get('overviewVersion')),
	widgets: [{ type: 'stat', gridX: 0, gridY: 0, gridWidth: 4, gridHeight: 2, title: 'Wrong', source: { nodeRelId: Number(get('mainNodeRelId')) }, settings: { aggregate: 'sum', field: 'no_such_column', filter: [], pageFilter: 'ignore' } }],
});
`,
		body: 'payload',
		test: `
pm.test('a stat on a column its source does not have answers 400', () => pm.expect(pm.response.code).to.eql(400));
`,
	}),
]))

journeys.push(folder('4 Builder shares the application', 'The builder shares the application read only with the reader and with the group of the user, and gives that group write rights on the main table. An application share sets the same rights on every table for every receiver, so the difference per person goes through a table share.', [
	whoami('builder'),
	step('Share the application with the reader', 'builder', 'POST', `${APP}/share`, {
		body: { nodeType: 'context', nodeId: '{{appId}}', receiver: '{{readerUser}}', receiverType: 'user', permissionRead: true, displayMode: 1 },
		test: `
status(200);
set('readerShareId', String(res.id));
`,
	}),
	step('Share the application with the group of the user', 'builder', 'POST', `${APP}/share`, {
		body: { nodeType: 'context', nodeId: '{{appId}}', receiver: '{{userGroup}}', receiverType: 'group', permissionRead: true, displayMode: 1 },
		test: `
status(200);
set('groupShareId', String(res.id));
`,
	}),
	step('Give the group of the user write rights on the main table', 'builder', 'POST', `${APP}/share`, {
		body: { nodeType: 'table', nodeId: '{{mainTableId}}', receiver: '{{userGroup}}', receiverType: 'group', permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: true },
		test: `
status(200);
`,
	}),
	step('Sharing with a user that does not exist is refused', 'builder', 'POST', `${APP}/share`, {
		body: { nodeType: 'context', nodeId: '{{appId}}', receiver: 'no-such-user-{{runId}}', receiverType: 'user', permissionRead: true },
		test: `
pm.test('a share with an account that does not exist is refused', () => pm.expect([400, 404]).to.include(pm.response.code));
`,
	}),
	...[['the share route', `${APP}/share`, `${APP}/share`], ['api/1', `${APP}/api/1/shares`, `${APP}/api/1/shares`]].flatMap(([route, create, remove]) => [
		step(`Sharing the application through ${route} with every flag sent as false gives no rights`, 'builder', 'POST', create, {
			body: { nodeType: 'context', nodeId: '{{appId}}', receiver: '{{outsiderUser}}', receiverType: 'user', permissionRead: false, permissionCreate: false, permissionUpdate: false, permissionDelete: false, permissionManage: false, displayMode: 0 },
			test: `
status(200);
set('noRightsShareId', String(res.id));
pm.test('the share carries no right', () => pm.expect([res.permissionRead, res.permissionCreate, res.permissionUpdate, res.permissionDelete, res.permissionManage]).to.eql([false, false, false, false, false]));
`,
		}),
		step(`The outsider reads no row through the share without rights made through ${route}`, 'outsider', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json`, {
			test: `
refused([403, 404]);
`,
		}),
		step(`The share without rights made through ${route} is removed again`, 'builder', 'DELETE', `${remove}/{{noRightsShareId}}`, {
			test: `
status(200);
`,
		}),
	]),
]))

journeys.push(folder('5 User adds, edits, links and deletes rows', 'A member of the group works in the shared application: reads its pages, adds a row linked to a lookup row, edits it, finds it, and deletes it.', [
	whoami('user'),
	step('The application is in the list of the user', 'user', 'GET', `${API}/applications?format=json`, {
		test: `
status(200);
pm.test('the shared application is listed', () => pm.expect(res.map(a => a.id)).to.include(Number(pm.collectionVariables.get('appId'))));
`,
	}),
	step('The user sees the page limited to the group', 'user', 'GET', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		test: `
status(200);
`,
	}),
	step('The user reads the rows', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		test: `
status(200);
pm.test('the answer is a page of rows', () => pm.expect(res.results).to.be.an('array'));
`,
	}),
	step('Add a row linked to the lookup row', 'user', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `
const row = Object.assign({}, useCase('mainRow'));
row[useCase('titleColumn')] = 'Journey ' + get('runId');
row[useCase('relationColumn')] = Number(get('lookupRowId'));
send({ data: row });
`,
		body: 'payload',
		test: `
status(200);
const id = res['@self'].id;
set('mainRowId', String(id));
pm.test('the link to the lookup row is stored', () => pm.expect(res[useCase('relationColumn')]).to.eql(Number(pm.collectionVariables.get('lookupRowId'))));
`,
	}),
	step('Add a second row the reader will try to change', 'user', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('titleColumn')] = 'Journey kept ' + get('runId');
send({ data: row });
`,
		body: 'payload',
		test: `
status(200);
set('keptRowId', String(res['@self'].id));
`,
	}),
	step('A column default is stored when the row does not give it', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows/{{keptRowId}}?format=json&shape=object`, {
		test: `
status(200);
const column = useCase('defaultColumn');
if (column) {
	pm.test('the default of ' + column + ' is stored', () => pm.expect(res[column]).to.eql(useCase('defaultValue')));
}
`,
	}),
	step('A row without its mandatory title is refused', 'user', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `send({ data: useCase('mainRowEdit') });`,
		body: 'payload',
		test: `
refused([400]);
hasMessage();
`,
	}),
	step('A link to a row that does not exist is refused', 'user', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('titleColumn')] = 'Journey dangling';
row[useCase('relationColumn')] = 2147483000;
send({ data: row });
`,
		body: 'payload',
		test: `
refused([400]);
hasMessage();
`,
	}),
	step('Edit the row', 'user', 'PUT', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json&shape=object`, {
		pre: `
const row = Object.assign({}, useCase('mainRowEdit'));
row[useCase('titleColumn')] = 'Journey edited ' + get('runId');
send({ data: row });
`,
		body: 'payload',
		test: `
status(200);
pm.test('the new title is stored', () => pm.expect(res[useCase('titleColumn')]).to.eql('Journey edited ' + pm.collectionVariables.get('runId')));
`,
	}),
	step('Edit the row with cells keyed by column id, as the API description says', 'user', 'PUT', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json`, {
		pre: `
const ids = get('mainColumnIds');
const cells = {};
cells[ids[useCase('titleColumn')]] = 'Journey cells ' + get('runId');
send({ data: cells });
`,
		body: 'payload',
		test: `
pm.test('a row update keyed by column id answers 200', () => pm.response.to.have.status(200));
`,
	}),
	step('The lookup row lists the row that links to it', 'user', 'GET', `${API}/tables/{{lookupTableId}}/rows/{{lookupRowId}}/relations?format=json`, {
		test: `
status(200);
pm.test('the linked row is listed', () => pm.expect(JSON.stringify(res)).to.include(String(pm.collectionVariables.get('mainRowId'))));
`,
	}),
	// A relation is written through the ordinary row update, like every other cell
	step('Unlink the row from the lookup row', 'user', 'PUT', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('relationColumn')] = null;
send({ data: row });
`,
		body: 'payload',
		test: `
status(200);
pm.test('the link is gone', () => pm.expect(res[useCase('relationColumn')] ?? null).to.satisfy(value => value === null || (Array.isArray(value) && value.length === 0)));
`,
	}),
	step('Link the row again', 'user', 'PUT', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('relationColumn')] = Number(get('lookupRowId'));
send({ data: row });
`,
		body: 'payload',
		test: `
status(200);
pm.test('the link is stored', () => pm.expect(JSON.stringify(res[useCase('relationColumn')])).to.include(String(pm.collectionVariables.get('lookupRowId'))));
`,
	}),
	step('Filter the rows on the link', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object&filter[{{relationColumn}}]={{lookupRowId}}`, {
		test: `
status(200);
pm.test('only the linked row is found', () => pm.expect(res.results.map(r => r['@self'].id)).to.eql([Number(pm.collectionVariables.get('mainRowId'))]));
`,
	}),
	step('Search the rows', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object&search=Journey kept {{runId}}`, {
		test: `
status(200);
pm.test('the searched row is found', () => pm.expect(res.results.map(r => r['@self'].id)).to.include(Number(pm.collectionVariables.get('keptRowId'))));
`,
	}),
	step('Count the rows per group, as the chart does', 'user', 'GET', `${API}/tables/{{mainTableId}}/aggregate?format=json&aggregate=count&groupBy={{groupColumn}}`, {
		test: `
status(200);
pm.test('the answer holds groups', () => pm.expect(JSON.stringify(res)).to.match(/group/i));
`,
	}),
	step('A filter on a column that does not exist is refused', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json&filter[no_such_column]=1`, {
		test: `
refused([400]);
hasMessage();
`,
	}),
	step('The user may not add rows to the lookup table, which is shared read only', 'user', 'POST', `${API}/tables/{{lookupTableId}}/rows?format=json&shape=object`, {
		pre: `send({ data: { name: 'Not allowed' } });`,
		body: 'payload',
		test: `
refused([403]);
hasMessage();
`,
	}),
	step('The user may not change the pages', 'user', 'PATCH', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		body: { title: 'Taken over' },
		test: `
refused([403]);
`,
	}),
	step('Delete the row', 'user', 'DELETE', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json`, {
		test: `
status(200);
`,
	}),
	step('The deleted row is gone', 'user', 'GET', `${API}/tables/{{mainTableId}}/rows/{{mainRowId}}?format=json`, {
		test: `
status(404);
`,
	}),
]))

journeys.push(folder('6 Reader reads and is refused every change', 'The reader has the application read only and is not in the group the extra page is limited to.', [
	whoami('reader'),
	step('The builder saves the application as a template of their own', 'builder', 'POST', `${API}/applications/{{appId}}/templates?format=json`, {
		body: { name: 'Private copy' },
		test: `
status(200);
set('privateTemplateId', String(res.id));
pm.test('the template is not instance-wide and copies no rows', () => pm.expect([res.instanceWide, res.hasRows]).to.eql([false, false]));
`,
	}),
	step('The reader may not save the application as a template', 'reader', 'POST', `${API}/applications/{{appId}}/templates?format=json`, {
		body: { name: 'Taken over' },
		test: `
refused([403]);
`,
	}),
	step('The template of the builder is not listed for the reader', 'reader', 'GET', `${API}/templates?format=json`, {
		test: `
status(200);
pm.test('the private template is left out', () => pm.expect(res.map(t => t.id)).to.not.include(Number(pm.collectionVariables.get('privateTemplateId'))));
`,
	}),
	step('The reader may not create an application from the template of the builder', 'reader', 'POST', `${API}/templates/{{privateTemplateId}}/applications?format=json`, {
		body: {},
		test: `
refused([404]);
`,
	}),
	step('The reader may not delete the template of the builder', 'reader', 'DELETE', `${API}/templates/{{privateTemplateId}}?format=json`, {
		test: `
refused([404]);
`,
	}),
	step('The reader may not make a template instance-wide', 'reader', 'PUT', `${API}/templates/{{privateTemplateId}}/instance-wide?format=json`, {
		body: { instanceWide: true },
		test: `
refused([403]);
`,
	}),
	step('The builder deletes the template', 'builder', 'DELETE', `${API}/templates/{{privateTemplateId}}?format=json`, {
		test: `
status(200);
`,
	}),
	step('The application is in the list of the reader', 'reader', 'GET', `${API}/applications?format=json`, {
		test: `
status(200);
pm.test('the shared application is listed', () => pm.expect(res.map(a => a.id)).to.include(Number(pm.collectionVariables.get('appId'))));
`,
	}),
	step('The application hides the page limited to a group', 'reader', 'GET', `${API}/applications/{{appId}}?format=json`, {
		test: `
status(200);
const pages = Object.values(res.pages || {});
pm.test('the limited page is not listed', () => pm.expect(pages.map(p => p.id)).to.not.include(Number(pm.collectionVariables.get('overviewPageId'))));
pm.test('the pages of the example are listed', () => pm.expect(pages.length).to.eql(useCase('pageCount')));
`,
	}),
	step('The page limited to a group is refused', 'reader', 'GET', `${API}/applications/{{appId}}/pages/{{overviewPageId}}?format=json`, {
		test: `
refused([403, 404]);
`,
	}),
	step('The reader reads the rows', 'reader', 'GET', `${API}/tables/{{mainTableId}}/rows/{{keptRowId}}?format=json&shape=object`, {
		test: `
status(200);
`,
	}),
	step('The reader may not add a row', 'reader', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('titleColumn')] = 'Not allowed';
send({ data: row });
`,
		body: 'payload',
		test: `
refused([403]);
hasMessage();
`,
	}),
	step('The reader may not edit a row', 'reader', 'PUT', `${API}/tables/{{mainTableId}}/rows/{{keptRowId}}?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('titleColumn')] = 'Not allowed';
send({ data: row });
`,
		body: 'payload',
		test: `
refused([403]);
hasMessage();
`,
	}),
	step('The reader may not delete a row', 'reader', 'DELETE', `${API}/tables/{{mainTableId}}/rows/{{keptRowId}}?format=json`, {
		test: `
refused([403]);
hasMessage();
`,
	}),
	step('The reader may not change the start page', 'reader', 'PATCH', `${API}/applications/{{appId}}/pages/{{startPageId}}?format=json`, {
		body: { title: 'Taken over' },
		test: `
refused([403]);
`,
	}),
	step('The reader may not rename the application', 'reader', 'PUT', `${API}/applications/{{appId}}?format=json`, {
		body: { name: 'Taken over' },
		test: `
refused([403]);
`,
	}),
	step('The reader may not export the application', 'reader', 'GET', `${API}/applications/{{appId}}/manifest?format=json`, {
		test: `
refused([403]);
`,
	}),
	step('The reader may not share the application further', 'reader', 'POST', `${APP}/share`, {
		body: { nodeType: 'context', nodeId: '{{appId}}', receiver: '{{outsiderUser}}', receiverType: 'user', permissionRead: true },
		test: `
refused([403]);
`,
	}),
	step('The reader is refused every write on both route forms of the application', 'reader', 'GET', `${API}/applications/{{appId}}?format=json`, {
		test: `
status(200);
const writes = ${JSON.stringify(READER_WRITES)};
const vars = { appId: pm.collectionVariables.get('appId'), startPageId: pm.collectionVariables.get('startPageId'), overviewPageId: pm.collectionVariables.get('overviewPageId') };
const auth = 'Basic ' + btoa(pm.variables.get('readerUser') + ':' + pm.variables.get('readerToken'));
for (const prefix of ['applications', 'contexts']) {
	for (const [method, path, legacy] of writes) {
		if (prefix === 'contexts' && !legacy) {
			continue;
		}
		const url = pm.variables.get('baseUrl') + '/ocs/v2.php/apps/tables/api/2/' + prefix + path.replace(/\\{(\\w+)\\}/g, (all, name) => vars[name] ?? '1') + '?format=json';
		pm.sendRequest({ url, method, header: { 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json', Authorization: auth }, body: { mode: 'raw', raw: '{}' } }, (error, response) => {
			pm.test(method + ' api/2/' + prefix + path + ' is refused with 403', () => {
				pm.expect(error).to.equal(null);
				pm.expect(response.code).to.equal(403);
			});
		});
	}
}
`,
	}),
	step('The row the reader tried to change is unchanged', 'reader', 'GET', `${API}/tables/{{mainTableId}}/rows/{{keptRowId}}?format=json&shape=object`, {
		test: `
status(200);
pm.test('the title is as the user wrote it', () => pm.expect(res[useCase('titleColumn')]).to.eql('Journey kept ' + pm.collectionVariables.get('runId')));
`,
	}),
]))

journeys.push(folder('7 Someone without a share has no access', 'An account the application is not shared with sees nothing of it.', [
	whoami('outsider'),
	step('The application is not in the list', 'outsider', 'GET', `${API}/applications?format=json`, {
		test: `
status(200);
pm.test('the application is not listed', () => pm.expect(res.map(a => a.id)).to.not.include(Number(pm.collectionVariables.get('appId'))));
`,
	}),
	step('The application is refused', 'outsider', 'GET', `${API}/applications/{{appId}}?format=json`, {
		test: `
refused([403, 404]);
`,
	}),
	step('The rows are refused', 'outsider', 'GET', `${API}/tables/{{mainTableId}}/rows?format=json`, {
		test: `
refused([403, 404]);
`,
	}),
	step('Adding a row is refused', 'outsider', 'POST', `${API}/tables/{{mainTableId}}/rows?format=json&shape=object`, {
		pre: `
const row = {};
row[useCase('titleColumn')] = 'Not allowed';
send({ data: row });
`,
		body: 'payload',
		test: `
refused([403, 404]);
`,
	}),
	step('The application file is refused', 'outsider', 'GET', `${API}/applications/{{appId}}/archive`, {
		test: `
refused([403, 404]);
`,
	}),
	step('The page filter of a page is not found', 'outsider', 'GET', `${API}/applications/{{appId}}/pages/{{startPageId}}/filter?format=json`, {
		test: `
status(404);
`,
	}),
	step('Keeping a page filter is not found', 'outsider', 'PUT', `${API}/applications/{{appId}}/pages/{{startPageId}}/filter?format=json`, {
		pre: `
send({ filters: [] });
`,
		body: 'payload',
		test: `
status(404);
`,
	}),
]))

journeys.push(folder('8 Builder exports the application and imports it as a copy', 'The builder exports the manifest with its rows, previews and imports it as a new application, downloads the application file, and imports an application file.', [
	whoami('builder'),
	step('Read the manifest to learn the slugs of its tables', 'builder', 'GET', `${API}/applications/{{appId}}/manifest?format=json`, {
		test: `
status(200);
pm.test('the manifest carries both tables', () => pm.expect(res.tables.length).to.eql(2));
set('rowsQuery', res.tables.map(t => 'rows[]=' + encodeURIComponent(t.slug)).join('&'));
`,
	}),
	step('Export the manifest with the rows of both tables', 'builder', 'GET', `${API}/applications/{{appId}}/manifest?format=json&{{rowsQuery}}`, {
		test: `
status(200);
pm.test('the manifest names the application', () => pm.expect(res.application.name).to.eql(pm.collectionVariables.get('appName')));
pm.test('the manifest carries rows', () => pm.expect(Object.keys(res.rows || {})).to.not.be.empty);
const copy = JSON.parse(JSON.stringify(res));
copy.application.name = pm.collectionVariables.get('appName') + ' copy';
if (copy.application.slug) { copy.application.slug = copy.application.slug + '-copy'; }
set('manifestCopy', copy);
const count = (rows) => Array.isArray(rows) ? rows.length : Object.keys(rows || {}).length;
set('exportedRowCounts', Object.fromEntries(Object.entries(res.rows || {}).map(([slug, rows]) => [slug, count(rows)])));
`,
	}),
	step('Asking rows of a table the application does not have is refused', 'builder', 'GET', `${API}/applications/{{appId}}/manifest?format=json&rows[]=no-such-table`, {
		test: `
refused([400]);
hasMessage();
`,
	}),
	step('Preview the import as a new application', 'builder', 'POST', `${API}/manifest/preview?format=json`, {
		pre: `send({ manifest: get('manifestCopy') });`,
		body: 'payload',
		test: `
status(200);
pm.test('the preview lists what it creates', () => pm.expect(JSON.stringify(res)).to.match(/create/));
`,
	}),
	step('An import without a manifest is refused with a message', 'builder', 'POST', `${API}/manifest/import?format=json`, {
		body: {},
		test: `
refused([400]);
pm.test('the refusal of an import without a manifest carries a message', () => pm.expect(message()).to.be.a('string').and.not.empty);
`,
	}),
	step('Import the manifest as a new application', 'builder', 'POST', `${API}/manifest/import?format=json`, {
		pre: `send({ manifest: get('manifestCopy') });`,
		body: 'payload',
		test: `
status(200);
const id = res.context;
pm.test('the answer names the new application', () => pm.expect(id).to.be.a('number'));
set('copyAppId', String(id));
set('copyImport', res);
`,
	}),
	step('The copy has the pages and tables of the original', 'builder', 'GET', `${API}/applications/{{copyAppId}}?format=json`, {
		test: `
status(200);
pm.test('it carries the new name', () => pm.expect(res.name).to.eql(pm.collectionVariables.get('appName') + ' copy'));
const pages = Object.values(res.pages || {});
pm.test('it has the pages of the original', () => pm.expect(pages.length).to.eql(get('appPages').length + 1));
const tables = Object.values(res.nodes || {}).filter(n => (n.node_type ?? n.nodeType) === 0).map(n => n.node_id ?? n.nodeId);
pm.test('it has two tables of its own', () => {
	pm.expect(tables.length).to.eql(2);
	pm.expect(tables).to.not.include(Number(pm.collectionVariables.get('mainTableId')));
});
set('copyTableIds', tables);
`,
	}),
	step('The tables of the copy hold the exported rows', 'builder', 'GET', `${API}/tables?format=json`, {
		test: `
status(200);
const ids = get('copyTableIds');
const copies = res.filter(t => ids.includes(t.id));
const counts = get('exportedRowCounts');
const total = Object.values(counts).reduce((a, b) => a + b, 0);
const inCopy = copies.reduce((sum, t) => sum + (t.rowsCount ?? t.rows_count ?? 0), 0);
pm.test('the copy on the same instance holds the ' + total + ' exported rows', () => pm.expect(inCopy).to.eql(total));
`,
	}),
	step('Download the application file', 'builder', 'GET', `${API}/applications/{{appId}}/archive`, {
		test: `
status(200);
pm.test('it is an application file', () => pm.expect(pm.response.headers.get('Content-Type')).to.include('application/vnd.nextcloud.tables.app+zip'));
pm.test('it is a ZIP', () => pm.expect(pm.response.stream.slice(0, 2).toString()).to.eql('PK'));
const fileName = pm.collectionVariables.get('appName').replace(/[^A-Za-z0-9]+/g, '-').replace(/^-+|-+$/g, '').toLowerCase() + '.tablesapp';
pm.test('the file is named after the application', () => pm.expect(pm.response.headers.get('Content-Disposition') || '').to.include(fileName));
`,
	}),
	step('Preview an application file', 'builder', 'POST', `${API}/archive/preview?format=json`, {
		formdata: [{ key: 'archive', type: 'file', src: 'tests/postman/fixtures/journey.tablesapp' }],
		test: `
status(200);
pm.test('the preview counts the rows per table', () => pm.expect(res).to.have.property('rowCounts'));
`,
	}),
	step('Import an application file as a new application', 'builder', 'POST', `${API}/archive/import?format=json`, {
		formdata: [{ key: 'archive', type: 'file', src: 'tests/postman/fixtures/journey.tablesapp' }],
		test: `
status(200);
const id = res.context;
pm.test('the answer names the new application', () => pm.expect(id).to.be.a('number'));
set('fileAppId', String(id));
`,
	}),
	step('An import without a file is refused with a message', 'builder', 'POST', `${API}/archive/import?format=json`, {
		formdata: [],
		test: `
refused([400]);
hasMessage();
`,
	}),
]))

journeys.push(folder('9 Clean-up', 'The builder deletes the applications and the tables of this run, so the run can be repeated on the same instance.', [
	whoami('builder'),
	step('Read the tables of the applications of this run', 'builder', 'GET', `${API}/applications/{{fileAppId}}?format=json`, {
		test: `
const fileTables = pm.response.code === 200 ? Object.values(res.nodes || {}).filter(n => (n.node_type ?? n.nodeType) === 0).map(n => n.node_id ?? n.nodeId) : [];
const all = [Number(get('mainTableId')), Number(get('lookupTableId'))].concat(get('copyTableIds') || [], fileTables).filter(id => id > 0);
set('cleanupTables', all);
`,
	}),
	...['fileAppId', 'copyAppId', 'appId'].map((variable) => step(`Delete the application in ${variable}`, 'builder', 'DELETE', `${API}/applications/{{${variable}}}?format=json`, {
		test: `
status(200);
`,
	})),
	...[0, 1, 2, 3, 4, 5].map((index) => step(`Delete table ${index + 1} of this run`, 'builder', 'DELETE', `${API}/tables/{{cleanupTable}}?format=json`, {
		pre: `
const tables = get('cleanupTables') || [];
pm.variables.set('cleanupTable', String(tables[${index}] ?? 0));
`,
		test: `
const tables = get('cleanupTables') || [];
if (tables[${index}] !== undefined) {
	status(200);
}
`,
	})),
	step('The application is gone', 'builder', 'GET', `${API}/applications/{{appId}}?format=json`, {
		test: `
status(404);
`,
	}),
]))

const collection = {
	info: {
		name: 'Tables app builder journeys',
		description: 'Every journey of the two example applications (see tests/COVERAGE.md) through api/2, once per use case in tests/postman/use-cases.json. Run it with `npm run test:newman`, which passes the app passwords in; see tests/README.md.',
		schema: 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
	},
	protocolProfileBehavior: { disableCookies: true },
	item: journeys,
	variable: [],
}

writeFileSync(join(here, 'tables-app-builder.postman_collection.json'), JSON.stringify(collection, null, '\t') + '\n')
