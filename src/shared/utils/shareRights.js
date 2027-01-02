/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The rights a builder can give one recipient of an application, from the
 * fewest to the most. Each level carries the rights of the one before it.
 */
export const SHARE_RIGHTS = ['read', 'edit', 'full']

/**
 * The level of a share that gives no data right, as the share API can create. It is
 * shown for such a share but not offered for others.
 */
export const NO_RIGHTS = 'none'

const FLAGS = {
	[NO_RIGHTS]: { read: false, create: false, update: false, delete: false, manage: false },
	read: { read: true, create: false, update: false, delete: false, manage: false },
	edit: { read: true, create: true, update: true, delete: false, manage: false },
	full: { read: true, create: true, update: true, delete: true, manage: false },
}

// The manage flag of an application share is never set: it would make the
// recipient a manager of the application, and managing a node stays with the node.

/**
 * The share flags of a level.
 *
 * @param {string} rights one of SHARE_RIGHTS; anything else gets every data right
 * @return {{read: boolean, create: boolean, update: boolean, delete: boolean, manage: boolean}}
 */
export function permissionsForRights(rights) {
	return { ...(FLAGS[rights] ?? FLAGS.full) }
}

/**
 * The rights of a level as the share routes take them, for creating a share
 * and for setting all its rights in one request. Manage is never sent.
 *
 * @param {string} rights one of SHARE_RIGHTS; anything else gets every data right
 * @return {{permissionRead: boolean, permissionCreate: boolean, permissionUpdate: boolean, permissionDelete: boolean}}
 */
export function shareRequestFlags(rights) {
	const flags = permissionsForRights(rights)
	return {
		permissionRead: flags.read,
		permissionCreate: flags.create,
		permissionUpdate: flags.update,
		permissionDelete: flags.delete,
	}
}

/**
 * The lowest level that holds every right a share has. A share with no
 * data right has NO_RIGHTS.
 *
 * @param {object|undefined} permissions share flags, as the application lists them
 * @return {string} one of SHARE_RIGHTS, or NO_RIGHTS
 */
export function rightsForPermissions(permissions) {
	if (!permissions) {
		return 'full'
	}
	if (permissions.delete) {
		return 'full'
	}
	if (permissions.create || permissions.update) {
		return 'edit'
	}
	return permissions.read ? 'read' : NO_RIGHTS
}

/**
 * The flags that differ between a share's rights and the wanted level.
 *
 * @param {object|undefined} current share flags now
 * @param {string} rights the wanted level
 * @return {Object<string, boolean>} flag name to its new value; empty when nothing changes
 */
export function permissionChanges(current, rights) {
	const wanted = permissionsForRights(rights)
	const changes = {}
	for (const flag of Object.keys(wanted)) {
		if (!current || Boolean(current[flag]) !== wanted[flag]) {
			changes[flag] = wanted[flag]
		}
	}
	return changes
}
