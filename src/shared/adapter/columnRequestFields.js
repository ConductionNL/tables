/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Fields the api/2 column routes take as JSON text, while a column reads them as lists
const JSON_TEXT_FIELDS = ['selectionOptions', 'selectionDefault', 'usergroupDefault']

/**
 * The fields of a column in the shape the api/2 column routes take them: the selection
 * options and defaults and the usergroup default as JSON text.
 *
 * @param {object} fields fields of a column in the api/2 read shape
 * @return {object} the same fields, ready to send
 */
export function columnRequestFields(fields) {
	const request = { ...fields }
	for (const key of JSON_TEXT_FIELDS) {
		if (key in request && request[key] !== null && typeof request[key] !== 'string') {
			request[key] = JSON.stringify(request[key])
		}
	}
	return request
}
