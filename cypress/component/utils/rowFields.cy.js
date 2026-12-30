/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { rowFields } from '../../../src/modules/grid/gridLayout.js'
import SelectionColumn from '../../../src/shared/components/ncTable/mixins/columnsTypes/selection.js'
import TextContactColumn from '../../../src/shared/components/ncTable/mixins/columnsTypes/textContact.js'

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

describe('rowFields on a contact column', () => {
	const parties = new TextContactColumn({ id: 7, title: 'Parties', type: 'text', subtype: 'contact' })

	it('shows the name of a resolved contact, not its uid', () => {
		const row = { data: [{ columnId: 7, value: { uid: 'maria-1', displayName: 'Maria de Groot' } }] }
		expect(rowFields(row, [parties])[0].value).to.equal('Maria de Groot')
	})

	it('shows the uid of a contact that could not be resolved', () => {
		expect(rowFields({ data: [{ columnId: 7, value: 'maria-1' }] }, [parties])[0].value).to.equal('maria-1')
	})
})
