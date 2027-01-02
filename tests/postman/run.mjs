/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs the journey collection once per use case and prints the totals. The run fails
// when an assertion fails, a request or script errors, or no assertion ran at all. The
// app passwords come from the environment (see tests/README.md), so no credential is
// written to a file.

import newman from 'newman'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const root = resolve(here, '..', '..')

const roles = ['builder', 'user', 'reader', 'outsider']
const envVar = []
const missing = []
for (const role of roles) {
	const user = process.env[`TABLES_${role.toUpperCase()}_USER`]
	const token = process.env[`TABLES_${role.toUpperCase()}_TOKEN`]
	if (!token) {
		missing.push(`TABLES_${role.toUpperCase()}_TOKEN`)
	}
	if (user) {
		envVar.push({ key: `${role}User`, value: user })
	}
	envVar.push({ key: `${role}Token`, value: token ?? '' })
}
if (process.env.TABLES_BASE_URL) {
	envVar.push({ key: 'baseUrl', value: process.env.TABLES_BASE_URL.replace(/\/$/, '') })
}
if (process.env.TABLES_USER_GROUP) {
	envVar.push({ key: 'userGroup', value: process.env.TABLES_USER_GROUP })
}
if (missing.length > 0) {
	console.error(`Set the app passwords first: ${missing.join(', ')}. See tests/README.md.`)
	process.exit(2)
}

let passed = 0
let failed = 0

newman.run({
	collection: join(here, 'tables-app-builder.postman_collection.json'),
	environment: join(here, 'tables-app-builder.postman_environment.json'),
	iterationData: join(here, 'use-cases.json'),
	envVar,
	workingDir: root,
	insecureFileRead: false,
	reporters: ['cli'],
	reporter: { cli: { noSummary: false } },
}).on('assertion', (error) => {
	if (error) {
		failed++
	} else {
		passed++
	}
}).on('done', (error, summary) => {
	if (error) {
		console.error(error)
		process.exit(1)
	}
	const errors = summary.run.failures.filter(failure => failure.error && failure.error.name !== 'AssertionError')
	for (const failure of errors) {
		console.log(`request error in "${failure.source?.name}": ${failure.error.name} ${failure.error.message}`)
	}
	const requestErrors = errors.length
	console.log('\nJourney totals')
	console.log(`  passed:            ${passed}`)
	console.log(`  failed:            ${failed}`)
	console.log(`  request errors:    ${requestErrors}`)
	process.exit(failed > 0 || requestErrors > 0 || passed === 0 ? 1 : 0)
})
