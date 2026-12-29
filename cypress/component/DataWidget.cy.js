/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import DataWidget from '../../src/modules/grid/widgets/DataWidget.vue'
import { useTablesStore } from '../../src/store/store.js'
import { useDataStore } from '../../src/store/data.js'

const sortByName = [{ columnId: 1, mode: 'ASC' }]

/**
 * Mounts a data widget for table 40, with the loads it starts answered by the store as it is.
 *
 * @param {object} table the table in the store
 */
function mountWidget(table) {
	// The widget reads its rows one page at a time through the api/2 rows listing
	cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', { ocs: { data: { results: [], total: 0, page: 1, pages: 0, limit: 25 } } }).as('tablePage')
	cy.mount(DataWidget, { props: { target: null } }).then(({ wrapper }) => {
		const tablesStore = useTablesStore()
		const dataStore = useDataStore()
		tablesStore.tables = [table]
		tablesStore.loadContextTable = cy.stub().as('loadTable').resolves()
		dataStore.loadColumnsFromBE = cy.stub().resolves()
		dataStore.loadRowsFromBE = cy.stub().resolves()
		dataStore.loadRelationsFromBE = cy.stub().resolves()
		cy.wrap(wrapper).as('wrapper')
		return wrapper.setProps({ target: { type: 'table', id: 40 } })
	})
}

describe('DataWidget', () => {
	it('starts a table in its saved sorting and keeps what the viewer did when it loads again', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: sortByName })

		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.vm.viewSetting).to.deep.equal({ presetSorting: sortByName })
			wrapper.vm.viewSetting = { ...wrapper.vm.viewSetting, searchString: 'open' }
			return wrapper.vm.load()
		})
		cy.get('@loadTable').should('have.been.calledTwice')
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.vm.viewSetting.searchString).to.equal('open')
			useTablesStore().tables = [{ id: 40, title: 'Tasks', sort: [...sortByName] }]
		})
		cy.get('@wrapper').should(wrapper => {
			expect(wrapper.vm.viewSetting).to.deep.equal({ presetSorting: sortByName, searchString: 'open' })
		})
	})

	it('keeps the viewer\'s sorting when loading the table again fails', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: sortByName })

		cy.get('@wrapper').should(wrapper => {
			expect(wrapper.vm.viewSetting).to.deep.equal({ presetSorting: sortByName })
		})
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', { statusCode: 500, body: {} })
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { ...wrapper.vm.viewSetting, searchString: 'open' }
			return wrapper.vm.load()
		})
		cy.get('@wrapper').should(wrapper => {
			expect(wrapper.vm.loadFailed).to.equal(true)
			expect(wrapper.vm.viewSetting).to.deep.equal({ presetSorting: sortByName, searchString: 'open' })
		})
	})
	it('takes over a new saved sorting and keeps the search', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })

		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.vm.viewSetting).to.deep.equal({})
			wrapper.vm.viewSetting = { searchString: 'open' }
			useTablesStore().tables = [{ id: 40, title: 'Tasks', sort: sortByName }]
		})
		cy.get('@wrapper').should(wrapper => {
			expect(wrapper.vm.viewSetting).to.deep.equal({ searchString: 'open', presetSorting: sortByName })
		})
	})

	it('shows the page it has while it loads it again', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.then(() => {
			useDataStore().loadColumnsFromBE = cy.stub().returns(new Promise(() => {}))
		})

		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.load()
		})
		cy.get('.data-widget__loading').should('exist')
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', { ocs: { data: { results: [{ id: 7, data: [] }], total: 1, page: 1, pages: 1, limit: 25 } } })
		cy.get('@wrapper').then(wrapper => wrapper.vm.loadPage(1))
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.load()
		})
		cy.get('.data-widget__loading').should('not.exist')
	})
})
