/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Whether a lock the user holds should be renewed now: it runs out before the poll after
 * the next one, so it cannot lapse between two polls while the page is open.
 *
 * @param {{expiresAt: string}|null} lock the lock the user holds
 * @param {number} now the time in milliseconds
 * @param {number} pollMs the time between two polls in milliseconds
 * @return {boolean} true when the lock should be renewed
 */
export function lockNeedsRenewal(lock, now, pollMs) {
	const expiresAt = Date.parse(lock?.expiresAt ?? '')
	return !Number.isNaN(expiresAt) && expiresAt - now <= 2 * pollMs
}
