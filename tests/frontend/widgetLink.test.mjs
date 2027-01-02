/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { serverPath, widgetLink } from '../../src/modules/grid/widgetLink.js'

describe('widgetLink', () => {
	it('takes a web address as an external link and a path as a link on this server', () => {
		assert.deepEqual(widgetLink('https://example.org/a'), { url: 'https://example.org/a', external: true })
		assert.deepEqual(widgetLink(' /apps/forms/s/abc '), { url: '/apps/forms/s/abc', external: false })
	})

	it('refuses what a browser could read as another host or a script', () => {
		for (const url of ['//evil.example', '/\\evil.example/login', '/\t/evil.example', '/apps\n/x', 'javascript:alert(1)', 'data:text/html,x', 'https://cloud.example/\\evil', '/apps/x y', '']) {
			assert.equal(widgetLink(url), null, JSON.stringify(url))
		}
		assert.equal(widgetLink(null), null)
	})
})

describe('the path of a link on this server', () => {
	it('leaves out a web root and index.php copied from the address bar', () => {
		assert.equal(serverPath('/index.php/apps/files/?dir=/Projects', ''), '/apps/files/?dir=/Projects')
		assert.equal(serverPath('/nextcloud/apps/tables/#/application/3', '/nextcloud'), '/apps/tables/#/application/3')
		assert.equal(serverPath('/nextcloud/index.php/apps/tables', '/nextcloud'), '/apps/tables')
	})

	it('keeps a path without them', () => {
		assert.equal(serverPath('/apps/tables/#/application/3', ''), '/apps/tables/#/application/3')
		assert.equal(serverPath('/nextcloudish/x', '/nextcloud'), '/nextcloudish/x')
		assert.equal(serverPath('/index.phpx', ''), '/index.phpx')
	})
})
