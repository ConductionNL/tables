/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateRemoteUrl } from '@nextcloud/router'

/**
 * The WebDAV search that finds a file by its id under the viewer's own root.
 * Files has no download URL by id, and a shared file has a different path for
 * every viewer, so the path is looked up for the person viewing.
 *
 * @param {string} userId the viewer
 * @param {string|number} fileId the Files node id, digits only
 * @return {string} the request body
 */
export function searchBody(userId, fileId) {
	if (!isFileId(fileId)) {
		throw new Error('Not a file id: ' + fileId)
	}
	return `<?xml version="1.0" encoding="UTF-8"?>
<d:searchrequest xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
	<d:basicsearch>
		<d:select><d:prop><oc:fileid/></d:prop></d:select>
		<d:from><d:scope><d:href>/files/${encodeURIComponent(userId)}</d:href><d:depth>infinity</d:depth></d:scope></d:from>
		<d:where><d:eq><d:prop><oc:fileid/></d:prop><d:literal>${fileId}</d:literal></d:eq></d:where>
	</d:basicsearch>
</d:searchrequest>`
}

/**
 * Whether a value is a Files node id: digits only, as a table cell may hold anything.
 *
 * @param {unknown} fileId the value
 * @return {boolean}
 */
function isFileId(fileId) {
	return (typeof fileId === 'string' || typeof fileId === 'number') && /^\d+$/.test(String(fileId))
}

/**
 * The file name at the end of a WebDAV href.
 *
 * @param {string} href the href
 * @return {string} the decoded last segment
 */
export function fileNameOf(href) {
	const segment = href.replace(/\/+$/, '').split('/').pop() ?? ''
	try {
		return decodeURIComponent(segment)
	} catch (e) {
		return segment
	}
}

/**
 * Finds a file of Files by its node id as the current user sees it. A file the
 * viewer cannot read is not found.
 *
 * @param {string|number} fileId the Files node id
 * @return {Promise<{url: string, name: string}|null>} its WebDAV url and name, or null
 */
export async function findOwnFile(fileId) {
	if (!isFileId(fileId)) {
		return null
	}
	const userId = getCurrentUser()?.uid
	if (!userId) {
		return null
	}
	const response = await axios({
		method: 'SEARCH',
		url: generateRemoteUrl('dav'),
		headers: { 'Content-Type': 'text/xml' },
		data: searchBody(userId, fileId),
	})
	const href = new DOMParser().parseFromString(response.data, 'application/xml')
		.getElementsByTagNameNS('DAV:', 'href')[0]?.textContent
	return href ? { url: new URL(href, window.location.origin).href, name: fileNameOf(href) } : null
}
