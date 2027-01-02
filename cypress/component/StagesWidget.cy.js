/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { createPinia, setActivePinia } from 'pinia'
import StagesWidget from '../../src/modules/grid/widgets/StagesWidget.vue'
import { useTablesStore } from '../../src/store/store.js'
import { useDataStore } from '../../src/store/data.js'
import { parseCol } from '../../src/shared/components/ncTable/mixins/columnParser.js'

const stage = parseCol({ id: 7, tableId: 5, type: 'selection', subtype: '', title: 'Stage', selectionDefault: '2', selectionOptions: [{ id: 1, label: 'Received' }, { id: 2, label: 'Checked' }, { id: 3, label: 'Decided' }] })
const name = parseCol({ id: 8, tableId: 5, type: 'text', subtype: 'line', title: 'Name' })
const rowWith = (id, stageId) => ({ id, tableId: 5, data: stageId === undefined ? [{ columnId: 8, value: 'Case ' + id }] : [{ columnId: 7, value: stageId }, { columnId: 8, value: 'Case ' + id }] })

/**
 * Mounts a stages widget on table 5 or view 9, with the store answering the loads.
 *
 * @param {object} options what the widget shows and what the store answers
 * @param {object} options.props props of the widget
 * @param {boolean} options.mayUpdate whether the viewer may change the rows
 * @param {object|null|false} options.row what reading the row of the page answers
 * @param {Array|false} options.rows what reading the rows answers
 * @param {Array} options.columns the columns of the table
 */
function mountStages({ props, mayUpdate = true, row = null, rows = [], columns = [stage, name] }) {
	const pinia = createPinia()
	setActivePinia(pinia)
	const tablesStore = useTablesStore()
	const dataStore = useDataStore()
	tablesStore.tables = [{ id: 5, title: 'Cases', isShared: !mayUpdate, onSharePermissions: { read: true, update: mayUpdate } }]
	tablesStore.views = [{ id: 9, tableId: 5, title: 'Open cases', isShared: !mayUpdate, onSharePermissions: { read: true, update: mayUpdate } }]
	tablesStore.loadContextTable = cy.stub().resolves()
	tablesStore.loadContextView = cy.stub().resolves()
	dataStore.columns = { 5: columns, 'view-9': columns }
	dataStore.rows = {}
	dataStore.loadColumnsFromBE = cy.stub().resolves(true)
	dataStore.loadRowsFromBE = cy.stub().as('loadRows').callsFake(async ({ viewId, tableId }) => {
		if (rows === false) {
			return false
		}
		dataStore.rows[viewId ? 'view-' + viewId : String(tableId)] = rows
		return true
	})
	dataStore.loadRowFromBE = cy.stub().as('loadRow').resolves(row)
	dataStore.updateRow = cy.stub().as('updateRow').resolves(true)
	cy.mount(StagesWidget, { props: { settings: { column: 7 }, ...props }, global: { plugins: [pinia], mixins: [{ methods: { t, n } }] } })
}

describe('StagesWidget', () => {
	it('reads only the row of a detail page and marks its stage', () => {
		mountStages({ props: { target: { type: 'table', id: 5 }, rowId: 11 }, row: rowWith(11, 3) })
		cy.get('@loadRow').should('have.been.calledOnceWith', { tableId: 5, rowId: 11 })
		cy.get('@loadRows').should('not.have.been.called')
		cy.get('[aria-current="step"]').should('have.text', 'Decided')
	})

	it('gives a reader the steps without buttons', () => {
		mountStages({ props: { target: { type: 'table', id: 5 }, rowId: 11 }, row: rowWith(11, 1), mayUpdate: false })
		cy.get('[data-cy="stagesWidgetStep"]').should('have.length', 3)
		cy.get('[data-cy="stagesWidgetSteps"] button').should('not.exist')
	})

	it('moves the row of the page for an editor and keeps its steps when the move takes it out of a view', () => {
		mountStages({ props: { target: { type: 'view', id: 9 }, rowId: 11 }, row: rowWith(11, 1) })
		cy.then(() => {
			useDataStore().loadRowFromBE = cy.stub().as('readAgain').resolves(rowWith(11, 3))
		})
		cy.contains('[data-cy="stagesWidgetSteps"] button', 'Decided').click()
		cy.get('@updateRow').should('have.been.calledOnceWith', { id: 11, isView: true, elementId: 9, data: [{ columnId: 7, value: 3 }] })
		cy.get('[aria-current="step"]').should('have.text', 'Decided')
		cy.get('[data-cy="stagesWidgetNoRow"]').should('not.exist')
	})

	it('marks the default option of the column for a row that stores no stage', () => {
		mountStages({ props: { target: { type: 'table', id: 5 }, rowId: 11 }, row: rowWith(11) })
		cy.get('[aria-current="step"]').should('have.text', 'Checked')
	})

	it('says the rows could not be loaded when the store answers a failed read', () => {
		mountStages({ props: { target: { type: 'table', id: 5 } }, rows: false })
		cy.get('[data-cy="stagesWidgetLoadFailed"]').should('exist')
	})

	it('groups the rows of the source by stage', () => {
		mountStages({ props: { target: { type: 'table', id: 5 } }, rows: [rowWith(1, 1), rowWith(2, 3), rowWith(3)] })
		cy.get('[data-cy="stagesWidgetStage"]').should('have.length', 3)
		cy.get('[data-cy="stagesWidgetStage"]').eq(1).should('contain.text', 'Case 3')
	})

	it('names a row as the heading of its detail page does, not by a number column before its title', () => {
		const amount = parseCol({ id: 6, tableId: 5, type: 'number', subtype: '', title: 'Amount' })
		const row = { id: 1, tableId: 5, data: [{ columnId: 7, value: 1 }, { columnId: 6, value: 42 }, { columnId: 8, value: 'Case 1' }] }
		mountStages({ props: { target: { type: 'table', id: 5 } }, rows: [row], columns: [stage, amount, name] })
		cy.get('[data-cy="stagesWidgetStage"]').eq(0).should('contain.text', 'Case 1').and('not.contain.text', '42')
	})
})
