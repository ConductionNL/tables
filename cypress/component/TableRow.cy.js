/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import TableRow from '../../src/shared/components/ncTable/partials/TableRow.vue'
import { ColumnTypes } from '../../src/shared/components/ncTable/mixins/columnHandler.js'
import TextLineColumn from '../../src/shared/components/ncTable/mixins/columnsTypes/textLine.js'

const columns = [
	new TextLineColumn({ id: 1, title: 'Name', type: ColumnTypes.TextLine }),
	new TextLineColumn({ id: 2, title: 'Notes', type: ColumnTypes.TextLine }),
]
const row = { id: 7, data: [{ columnId: 1, value: 'Ada' }, { columnId: 2, value: 'Note' }] }

function rowProps(rights) {
	return {
		row,
		columns,
		elementId: 1,
		isView: false,
		config: { showActions: true, canEditRows: false, canDeleteRows: false, canCreateRows: false, ...rights },
	}
}

describe('TableRow actions cell', () => {
	it('keeps the actions cell for a reader so the row has as many cells as the header', () => {
		cy.mount(TableRow, { props: rowProps({}) })

		cy.get('tr td').should('have.length', columns.length + 1)
		cy.get('tr td').last().should('have.class', 'sticky')
		cy.get('[data-cy="rowActionMenu"]').should('not.exist')
	})

	it('shows the edit and delete actions to an editor', () => {
		cy.mount(TableRow, { props: rowProps({ canEditRows: true, canDeleteRows: true }) })

		cy.get('tr td').should('have.length', columns.length + 1)
		cy.get('[data-cy="rowActionMenu"]').should('exist')
	})

	it('has no actions cell when actions are not shown', () => {
		cy.mount(TableRow, { props: rowProps({ showActions: false }) })

		cy.get('tr td').should('have.length', columns.length)
	})
})
