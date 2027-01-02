/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { NO_RIGHTS, permissionChanges, permissionsForRights, rightsForPermissions, SHARE_RIGHTS, shareRequestFlags } from '../../src/shared/utils/shareRights.js'

describe('rights of a recipient of an application', () => {
	it('gives each level the rights of the one before it', () => {
		const flagNames = ['read', 'create', 'update', 'delete']
		let previousCount = 0
		for (const level of SHARE_RIGHTS) {
			const count = flagNames.filter(flag => permissionsForRights(level)[flag]).length
			assert.ok(count > previousCount, `${level} holds more rights than the level before`)
			previousCount = count
		}
	})

	it('keeps a reader from changing anything', () => {
		assert.deepEqual(permissionsForRights('read'), { read: true, create: false, update: false, delete: false, manage: false })
	})

	it('reads the level back from the flags of every level', () => {
		for (const level of SHARE_RIGHTS) {
			assert.equal(rightsForPermissions(permissionsForRights(level)), level)
		}
	})

	it('treats a share without flags as holding every data right, as the migration does', () => {
		assert.equal(rightsForPermissions(undefined), 'full')
	})

	it('reads a share with no right set as no access, and saving it unchanged changes nothing', () => {
		const none = { read: false, create: false, update: false, delete: false, manage: false }
		assert.equal(rightsForPermissions(none), NO_RIGHTS)
		assert.equal(rightsForPermissions({ ...none, manage: true }), NO_RIGHTS)
		assert.deepEqual(permissionChanges(none, rightsForPermissions(none)), {})
		assert.ok(!SHARE_RIGHTS.includes(NO_RIGHTS))
	})

	it('lists only the flags that change', () => {
		assert.deepEqual(permissionChanges(permissionsForRights('full'), 'edit'), { delete: false })
		assert.deepEqual(permissionChanges(permissionsForRights('edit'), 'edit'), {})
	})

	it('never sets the manage flag', () => {
		for (const level of SHARE_RIGHTS) {
			assert.equal(permissionsForRights(level).manage, false)
		}
	})

	it('lists every flag when the share has none yet', () => {
		assert.deepEqual(Object.keys(permissionChanges(undefined, 'read')).sort(), ['create', 'delete', 'manage', 'read', 'update'])
	})

	it('sends the rights of a level to the share routes without manage', () => {
		assert.deepEqual(shareRequestFlags('read'), { permissionRead: true, permissionCreate: false, permissionUpdate: false, permissionDelete: false })
		assert.deepEqual(shareRequestFlags('edit'), { permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: false })
		assert.deepEqual(shareRequestFlags('full'), { permissionRead: true, permissionCreate: true, permissionUpdate: true, permissionDelete: true })
	})
})
