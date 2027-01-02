/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import { WIDGET_FILTER_OPERATORS, widgetFilterOperatorOptions } from '../../src/modules/grid/widgets/aggregateFilters.js'
import { getFilterWithId } from '../../src/shared/components/ncTable/mixins/filter.js'

// the operators the rows listing accepts, as lib/Constants/FilterOperator.php lists them
const serverOperators = [...readFileSync(new URL('../../lib/Constants/FilterOperator.php', import.meta.url), 'utf8')
	.matchAll(/case \w+ = '([^']+)'/g)].map(match => match[1])

describe('widget filter operators', () => {
	it('offers only operators the server accepts', () => {
		for (const operator of WIDGET_FILTER_OPERATORS) {
			assert.ok(serverOperators.includes(operator), operator)
		}
	})

	it('labels each operator with the translated filter label', () => {
		const options = widgetFilterOperatorOptions()
		assert.deepEqual(options.map(option => option.value), WIDGET_FILTER_OPERATORS)
		for (const option of options) {
			assert.equal(option.label, getFilterWithId(option.value).label)
			assert.notEqual(option.label, option.value)
		}
	})

	it('is the operator list of the widget settings form', () => {
		const form = readFileSync(new URL('../../src/modules/grid/SchemaForm.vue', import.meta.url), 'utf8')
		assert.match(form, /options: widgetFilterOperatorOptions\(\)/)
	})
})
