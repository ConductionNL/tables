/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { isWebAddress, resolveLinkTarget } from '../../src/modules/grid/linkTarget.js'

const where = {
	tables: [{ id: 3 }],
	views: [{ id: 9 }],
	context: { pages: { 11: { id: 11, slug: 'overview' } } },
	contextId: 4,
}

describe('resolveLinkTarget', () => {
	it('opens a web address as a link', () => {
		assert.deepEqual(resolveLinkTarget({ kind: 'url', target: 'https://example.com/a' }, where), { href: 'https://example.com/a' })
	})

	it('opens the address it checked, without the tabs and line breaks the browser would drop', () => {
		assert.deepEqual(resolveLinkTarget({ kind: 'url', target: 'https://exam\tple.com/a\nb' }, where), { href: 'https://example.com/ab' })
	})

	it('gives a stored address that is not a web address no target', () => {
		for (const target of ['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', '/relative', '']) {
			assert.equal(resolveLinkTarget({ kind: 'url', target }, where), null, target)
		}
	})

	it('opens a table or view the viewer has, whatever the type of its id', () => {
		assert.deepEqual(resolveLinkTarget({ kind: 'table', target: '3' }, where), { to: '/table/3' })
		assert.deepEqual(resolveLinkTarget({ kind: 'view', target: 9 }, where), { to: '/view/9' })
		assert.equal(resolveLinkTarget({ kind: 'table', target: '4' }, where), null)
	})

	it('opens a page of the application by its slug', () => {
		assert.deepEqual(resolveLinkTarget({ kind: 'page', target: 'overview' }, where), { to: '/application/4/page/11' })
		assert.equal(resolveLinkTarget({ kind: 'page', target: 'gone' }, where), null)
	})

	it('leads nowhere for a broken link, an unknown kind or no link', () => {
		assert.equal(resolveLinkTarget({ kind: 'url', target: 'https://example.com', broken: true }, where), null)
		assert.equal(resolveLinkTarget({ kind: 'file', target: '1' }, where), null)
		assert.equal(resolveLinkTarget(undefined, where), null)
	})
})

describe('isWebAddress', () => {
	it('accepts only http and https addresses', () => {
		assert.equal(isWebAddress('http://example.com'), true)
		assert.equal(isWebAddress('https://example.com'), true)
		assert.equal(isWebAddress('ftp://example.com'), false)
		assert.equal(isWebAddress(' javascript:alert(1)'), false)
		assert.equal(isWebAddress(null), false)
	})
})
