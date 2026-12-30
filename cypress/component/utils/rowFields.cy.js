/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { rowFields } from '../../../src/modules/grid/gridLayout.js'
import SelectionColumn from '../../../src/shared/components/ncTable/mixins/columnsTypes/selection.js'

const options = [{ id: 1, label: 'Open' }, { id: 2, label: 'In progress' }, { id: 3, label: 'Closed' }]
const status = (selectionDefault) => new SelectionColumn({ id: 5, title: 'Status', type: 'selection', subtype: '', selectionOptions: options, selectionDefault })

describe('rowFields on a selection column', () => {
	it('shows the stored option', () => {
		expect(rowFields({ data: [{ columnId: 5, value: 2 }] }, [status('1')])[0].value).to.equal('In progress')
	})

	it('shows the default option when the row has no cell', () => {
		expect(rowFields({ data: [] }, [status('1')])[0].value).to.equal('Open')
	})

	it('stays empty when the column has no default', () => {
		expect(rowFields({ data: [] }, [status('')])[0].value).to.equal('')
	})
})
