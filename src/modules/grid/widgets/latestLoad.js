/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Runs the requests of one load and settles the widget with the outcome, unless a newer load
 * started meanwhile: an overtaken load changes nothing, whether it succeeded or failed.
 *
 * @param {() => boolean} isLatest tells whether this load is still the newest
 * @param {() => Array<Promise>} requests starts the requests and returns their promises
 * @param {(outcome: {results?: Array, failed?: boolean, error?: Error}) => void} settle receives {results} or {failed: true, error}
 * @return {Promise<void>}
 */
export async function loadLatest(isLatest, requests, settle) {
	let outcome
	try {
		outcome = { results: await Promise.all(requests()) }
	} catch (e) {
		outcome = { failed: true, error: e }
	}
	if (isLatest()) {
		settle(outcome)
	}
}
