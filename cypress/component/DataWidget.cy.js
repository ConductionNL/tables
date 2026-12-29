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
		// The shared store would answer a page cached by an earlier case
		dataStore.rowPages = {}
		dataStore.rowItems = {}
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
			return wrapper.vm.load(true)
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

	it('pages through the rows listing with one pager', () => {
		const pageOf = page => ({ ocs: { data: { results: [{ id: page, data: [] }], total: 120, page, pages: 3, limit: 50 } } })
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', req => {
			req.reply(pageOf(Number(new URL(req.url).searchParams.get('page') ?? 1)))
		}).as('rowsPage')
		cy.get('@wrapper').then(wrapper => wrapper.vm.loadPage(1, true))
		cy.wait('@rowsPage')

		cy.get('[data-cy="dataWidgetPager"]').should('have.length', 1).as('pager')
		cy.get('@pager').should('contain.text', 'Page 1 of 3, 120 rows')
		cy.get('@pager').find('nav').should('have.length', 1)
		cy.get('@pager').find('button[aria-label="Previous page"]').should('be.disabled')
		cy.get('@pager').find('button[aria-label="Page 3"]').should('exist')

		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows?page=2*', pageOf(2)).as('secondPage')
		cy.get('@pager').find('button[aria-label="Next page"]').click()
		cy.wait('@secondPage')
		cy.get('@pager').should('contain.text', 'Page 2 of 3, 120 rows')
		cy.get('@pager').find('button[aria-current="page"]').should('have.attr', 'aria-label', 'Page 2')
	})

	it('answers a page it has read from the store, and reads it again when forced', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.get('@tablePage.all').should('have.length', 1)

		cy.get('@wrapper').then(wrapper => wrapper.vm.loadPage(1))
		cy.get('@tablePage.all').should('have.length', 1)
		cy.get('@wrapper').then(wrapper => wrapper.vm.loadPage(1, true))
		cy.get('@tablePage.all').should('have.length', 2)
	})

	it('names its cards by the title field of the widget when it is a column of the table', () => {
		const element = { id: 40, viewSettings: { cardTitleSource: 3, cardBackgroundSource: 2 } }
		const shown = DataWidget.computed.shownElement.call({ element, columns: [{ id: 2 }, { id: 3 }, { id: 5 }], settings: { titleField: '5' } })
		expect(shown.viewSettings).to.deep.equal({ cardTitleSource: 5, cardBackgroundSource: 2 })
		expect(element.viewSettings.cardTitleSource).to.equal(3)
	})

	it('keeps the card title source of the table for an empty title field or one that is not its column', () => {
		const element = { id: 40, viewSettings: { cardTitleSource: 3 } }
		for (const titleField of ['', '99', undefined]) {
			const shown = DataWidget.computed.shownElement.call({ element, columns: [{ id: 2 }, { id: 3 }], settings: { titleField } })
			expect(shown).to.equal(element)
		}
		expect(DataWidget.computed.shownElement.call({ element: null, columns: [], settings: { titleField: '3' } })).to.equal(null)
	})
})
