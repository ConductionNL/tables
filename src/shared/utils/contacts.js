/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

const contactsByUid = new Map()

/**
 * The contact with this UID as the current user sees it, fetched once per page load.
 *
 * @param {string} uid vCard UID
 * @return {Promise<object>} the contact, with available false when the user cannot see it
 */
export function fetchContact(uid) {
	if (!contactsByUid.has(uid)) {
		const url = generateOcsUrl('/apps/tables/api/2/contacts/contact')
		contactsByUid.set(uid, axios.get(url, { params: { uid } })
			.then(response => response.data.ocs.data)
			.catch(() => ({ uid, available: false })))
	}
	return contactsByUid.get(uid)
}

/**
 * Contacts in the current user's address books whose name, organisation or email address
 * contains the term.
 *
 * @param {string} search text to look for
 * @return {Promise<object[]>}
 */
export async function searchContacts(search) {
	const url = generateOcsUrl('/apps/tables/api/2/contacts')
	const response = await axios.get(url, { params: { search, limit: 20 } })
	const items = response.data.ocs.data
	items.forEach(item => contactsByUid.set(item.uid, Promise.resolve(item)))
	return items
}

/**
 * The second line of a contact: organisation and email address.
 *
 * @param {object} contact contact
 * @return {string}
 */
export function contactDetails(contact) {
	return [contact?.organisation, contact?.email].filter(Boolean).join(' · ')
}
