/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Creates something on the server and then loads it. The create decides the outcome: a failed
 * create rejects, a failed load is reported by the loader and still answers the created id, so a
 * dialog does not offer to create it a second time.
 *
 * @param {() => Promise<number>} create sends the create and answers the new id
 * @param {(id: number) => Promise<unknown>} load loads what was created
 * @return {Promise<number>} the new id
 */
export async function createThenLoad(create, load) {
	const id = await create()
	try {
		await load(id)
	} catch (e) {
		// the loader shows its own error; the created item exists all the same
	}
	return id
}
