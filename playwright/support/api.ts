/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { APIRequestContext } from '@playwright/test'

export interface TestUser {
	userId: string
	password: string
}

type OcsRequestForm = Record<string, string | number | boolean>
type OcsRequestData = Record<string, unknown>

const REQUEST_TIMEOUT = 30000

async function fetchRequestToken(
	request: APIRequestContext,
	user: TestUser,
) {
	let lastError: Error | null = null

	for (let attempt = 1; attempt <= 3; attempt++) {
		try {
			const requestTokenRes = await request.get('/index.php/csrftoken', {
				timeout: REQUEST_TIMEOUT,
				headers: {
					Authorization:
						'Basic '
						+ Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
				},
			})

			if (!requestTokenRes.ok()) {
				throw new Error(`Failed to fetch CSRF token: ${requestTokenRes.status()}`)
			}

			const { token } = await requestTokenRes.json()
			if (!token) {
				throw new Error('CSRF token response did not include a token')
			}

			return token
		} catch (error: unknown) {
			lastError = error instanceof Error ? error : new Error(String(error))
		}

		await new Promise(resolve => setTimeout(resolve, attempt * 1000))
	}

	throw lastError ?? new Error('Failed to fetch CSRF token')
}

export async function createRandomUser(request: APIRequestContext) {
	const password = 'extremelySafePassword123'
	let userId = ''
	let lastError: Error | null = null

	// Stagger the initial request slightly to avoid race conditions on the admin account
	await new Promise(resolve => setTimeout(resolve, Math.random() * 1500))

	for (let attempt = 1; attempt <= 5; attempt++) {
		userId = 'user_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10)
		try {
			const res = await request.post('/ocs/v2.php/cloud/users?format=json', {
				timeout: REQUEST_TIMEOUT,
				headers: {
					'OCS-APIRequest': 'true',
					Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
				},
				form: {
					userid: userId,
					password,
					displayname: userId,
				},
			})

			if (res.ok()) {
				return { userId, password }
			}
			lastError = new Error(`Failed to create user (attempt ${attempt}): ` + (await res.text()))
		} catch (error: unknown) {
			lastError = error instanceof Error ? error : new Error(String(error))
		}
		// Wait before retry
		await new Promise(resolve => setTimeout(resolve, attempt * 1500))
	}

	throw lastError || new Error('Failed to create user after multiple attempts')
}

export async function setUserDisplayName(request: APIRequestContext, userId: string, displayName: string) {
	const res = await request.put(`/ocs/v2.php/cloud/users/${encodeURIComponent(userId)}?format=json`, {
		timeout: REQUEST_TIMEOUT,
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
		},
		form: {
			key: 'displayname',
			value: displayName,
		},
	})
	if (!res.ok()) {
		throw new Error('Failed to set display name: ' + (await res.text()))
	}
}

export async function ocsRequest(
	request: APIRequestContext,
	user: TestUser,
	options: { method: string; url: string; data?: OcsRequestData; form?: OcsRequestForm },
) {
	const res = await request.fetch(options.url, {
		timeout: REQUEST_TIMEOUT,
		method: options.method,
		headers: {
			'OCS-APIRequest': 'true',
			Authorization:
				'Basic '
				+ Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
			'Content-Type': options.form
				? 'application/x-www-form-urlencoded'
				: 'application/json',
		},
		data: options.data,
		form: options.form,
	})

	if (!res.ok()) {
		throw new Error(
			`OCS Request failed: ${options.method} ${
				options.url
			} - ${await res.text()}`,
		)
	}

	return res
}

export async function createGroup(
	request: APIRequestContext,
	groupName: string,
) {
	await request.post('/ocs/v2.php/cloud/groups?format=json', {
		timeout: REQUEST_TIMEOUT,
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
		},
		form: {
			groupid: groupName,
			displayname: groupName,
		},
	})
}

export async function addUserToGroup(
	request: APIRequestContext,
	userId: string,
	groupId: string,
) {
	await request.post(`/ocs/v2.php/cloud/users/${userId}/groups?format=json`, {
		timeout: REQUEST_TIMEOUT,
		headers: {
			'OCS-APIRequest': 'true',
			Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
		},
		form: {
			groupid: groupId,
		},
	})
}

export async function uploadFile(
	request: APIRequestContext,
	user: TestUser,
	fileName: string,
	mimeType: string,
	content: Buffer | string,
) {
	const token = await fetchRequestToken(request, user)

	const res = await request.put(`/remote.php/webdav/${fileName}`, {
		timeout: REQUEST_TIMEOUT,
		headers: {
			requesttoken: token,
			'Content-Type': mimeType,
			Authorization:
				'Basic '
				+ Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
		},
		data: content,
	})

	if (!res.ok()) {
		throw new Error(`Upload failed: ${await res.text()}`)
	}

	// OC-FileId is the zero-padded file id followed by the instance id
	return Number.parseInt(res.headers()['oc-fileid'] ?? '', 10)
}

/** The base of the Tables api/2 routes. */
export const TABLES_API = '/ocs/v2.php/apps/tables/api/2'

/**
 * @param user the user to authenticate as
 * @return the Authorization header value for basic auth
 */
export function basicAuth(user: TestUser) {
	return 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64')
}

/**
 * Calls a Tables api/2 route and returns the data of its OCS answer. A call that fails
 * throws with its status, so a failed setup call fails the test where it happens.
 *
 * @param request the request context to call through
 * @param user the user to call as
 * @param method the HTTP method
 * @param path the route below TABLES_API, with or without a query
 * @param body the JSON body
 */
export async function ocsData(request: APIRequestContext, user: TestUser, method: string, path: string, body?: OcsRequestData) {
	const res = await ocsRequest(request, user, { method, url: `${TABLES_API}${path}${path.includes('?') ? '&' : '?'}format=json`, data: body })
	return (await res.json()).ocs.data
}

/**
 * @param request the request context to call through
 * @param user the owner of the file
 * @param fileName the path of the file in the user's files
 * @return the file id of a file, read over WebDAV
 */
export async function fileId(request: APIRequestContext, user: TestUser, fileName: string): Promise<string> {
	const res = await request.fetch(`/remote.php/dav/files/${user.userId}/${fileName}`, {
		method: 'PROPFIND',
		headers: { Authorization: basicAuth(user), Depth: '0', 'Content-Type': 'application/xml' },
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const id = /<oc:fileid>(\d+)<\/oc:fileid>/.exec(await res.text())?.[1]
	if (!id) {
		throw new Error(`No file id for ${fileName} (status ${res.status()})`)
	}
	return id
}

/**
 * Creates a table, an application holding it, and one page of that application.
 *
 * @param request the request context to call through
 * @param user the owner
 * @param name the name of the application; the table is named after it
 * @param pageTitle the title of the page
 */
export async function createApplicationWithPage(request: APIRequestContext, user: TestUser, name: string, pageTitle = 'Media') {
	const table = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name + ' table' } })
	const tableId = (await table.json()).id
	const context = await ocsData(request, user, 'POST', '/contexts', { name, iconName: 'star', description: '', nodes: [{ id: tableId, type: 0, permissions: 1 }] })
	const page = await ocsData(request, user, 'POST', `/contexts/${context.id}/pages`, { title: pageTitle })
	return { contextId: context.id as number, pageId: page.id as number }
}

/**
 * Shares an application with a user, with read permission, shown in their navigation.
 *
 * @param request the request context to call through
 * @param owner the owner of the application
 * @param contextId the application
 * @param receiver the user it is shared with
 */
export async function shareApplication(request: APIRequestContext, owner: TestUser, contextId: number, receiver: TestUser) {
	await ocsRequest(request, owner, {
		method: 'POST',
		url: '/index.php/apps/tables/api/1/shares',
		data: { nodeId: contextId, nodeType: 'context', receiver: receiver.userId, receiverType: 'user', permissionRead: true, displayMode: 2 },
	})
}
