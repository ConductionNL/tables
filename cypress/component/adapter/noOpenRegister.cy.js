/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const sources = import.meta.glob('../../../src/shared/adapter/**/*.{js,ts,vue}', { query: '?raw', import: 'default', eager: true })

describe('the data adapter', () => {
	it('has helpers to check', () => {
		expect(Object.keys(sources)).to.have.length.greaterThan(0)
	})

	it('neither imports nor calls OpenRegister', () => {
		for (const [file, source] of Object.entries(sources)) {
			expect(source, file).not.to.match(/openregister|@self|x-openregister-/i)
		}
	})
})
