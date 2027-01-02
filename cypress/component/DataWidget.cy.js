/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import DataWidget from '../../src/modules/grid/widgets/DataWidget.vue'
import { useTablesStore } from '../../src/store/store.js'
import { useDataStore } from '../../src/store/data.js'
import NcTable from '../../src/shared/components/ncTable/NcTable.vue'
import { parseCol } from '../../src/shared/components/ncTable/mixins/columnParser.js'

const sortByName = [{ columnId: 1, mode: 'ASC' }]

/**
 * Mounts a data widget for table 40, with the loads it starts answered by the store as it is.
 *
 * @param {object} table the table in the store
 * @param {object} props more props of the widget
 */
function mountWidget(table, props = {}) {
	// The widget reads its rows one page at a time through the api/2 rows listing
	cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', { ocs: { data: { results: [], total: 0, page: 1, pages: 0, limit: 25 } } }).as('tablePage')
	cy.mount(DataWidget, { props: { target: null, ...props } }).then(({ wrapper }) => {
		const tablesStore = useTablesStore()
		const dataStore = useDataStore()
		tablesStore.tables = [table]
		tablesStore.loadContextTable = cy.stub().as('loadTable').resolves()
		tablesStore.validateExportAccess = cy.stub().resolves({ ok: true })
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

	it('sends the sort of a list page to the server, and its changes', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] }, { sort: sortByName })
		cy.wait('@tablePage').its('request.url').should('contain', 'sort=1')

		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { ...wrapper.vm.viewSetting, presetSorting: [{ columnId: 2, mode: 'DESC' }] }
		})
		cy.wait('@tablePage').its('request.url').should('contain', 'sort=-2')
	})

	it('sends the saved sort of a table in place of a column header sort, as the table shows it', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: sortByName })
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { ...wrapper.vm.viewSetting, sorting: [{ columnId: 3, mode: 'ASC' }] }
			return wrapper.vm.loadPage(1, true)
		})
		cy.get('@tablePage.all').then(calls => {
			expect(new URL(calls[calls.length - 1].request.url).searchParams.get('sort')).to.equal('1')
		})
	})

	it('clears the page and handles the error when reading a page for a new search fails', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.pageRows = [{ id: 7, data: [] }]
			wrapper.vm.total = 1
		})
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', { statusCode: 500, body: {} }).as('failed')
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { ...wrapper.vm.viewSetting, searchString: 'open' }
		})
		cy.wait('@failed')
		cy.get('@wrapper').should(wrapper => {
			expect(wrapper.vm.pageRows).to.deep.equal([])
			expect(wrapper.vm.total).to.equal(0)
		})
	})

	it('exports every row of the table, not the page it shows', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', req => {
			const params = new URL(req.url).searchParams
			const page = Number(params.get('page'))
			req.reply({ ocs: { data: { results: [{ id: page * 10, data: [] }, { id: page * 10 + 1, data: [] }], total: 4, page, pages: 2, limit: Number(params.get('limit')) } } })
		}).as('exportPage')
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { searchString: 'open' }
			wrapper.vm.downloadCsv = cy.stub().as('downloadCsv')
			return wrapper.vm.downloadCSV(null, false)
		})
		cy.get('@downloadCsv').should('have.been.calledOnce').then(stub => {
			expect(stub.firstCall.args[0].map(row => row.id)).to.deep.equal([10, 11, 20, 21])
		})
		cy.get('@exportPage.all').then(calls => {
			const exportCalls = calls.filter(call => new URL(call.request.url).searchParams.get('limit') === '500')
			expect(exportCalls).to.have.length(2)
			// Every row of the table, whatever the viewer searched
			expect(new URL(exportCalls[0].request.url).searchParams.get('search')).to.equal(null)
		})
	})

	it('exports every row that matches the search when the table asks for the filtered rows', () => {
		mountWidget({ id: 40, title: 'Tasks', sort: [] })
		cy.intercept('GET', '**/apps/tables/api/2/tables/40/rows*', req => {
			const page = Number(new URL(req.url).searchParams.get('page'))
			req.reply({ ocs: { data: { results: [{ id: page, data: [] }], total: 2, page, pages: 2, limit: 500 } } })
		}).as('exportPage')
		cy.get('@wrapper').then(wrapper => {
			wrapper.vm.viewSetting = { searchString: 'open' }
			wrapper.vm.downloadCsv = cy.stub().as('downloadCsv')
			return wrapper.vm.downloadCSV(null, true)
		})
		cy.get('@downloadCsv').should('have.been.calledOnce').then(stub => {
			expect(stub.firstCall.args[0].map(row => row.id)).to.deep.equal([1, 2])
		})
		cy.get('@exportPage.all').then(calls => {
			const last = new URL(calls[calls.length - 1].request.url).searchParams
			expect(last.get('search')).to.equal('open')
			expect(last.get('limit')).to.equal('500')
		})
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

describe('NcTable under server paging', () => {
	const columns = [
		parseCol({ id: 1, type: 'text', subtype: 'line', title: 'Title' }),
		parseCol({ id: 2, type: 'text', subtype: 'line', title: 'Owner' }),
	]
	const rowOf = (id, title, owner) => ({ id, data: [{ columnId: 1, value: title }, { columnId: 2, value: owner }] })
	const shownRows = (viewSetting, rows) => {
		const table = { serverPaging: true, viewSetting, rows, columns }
		table.clientViewSetting = NcTable.computed.clientViewSetting.call(table)
		table.getSearchedAndFilteredRows = NcTable.computed.getSearchedAndFilteredRows.call(table)
		return NcTable.computed.getSearchedAndFilteredAndSortedRows.call(table)
	}

	it('shows every row of the page the server searched, in the server\'s order', () => {
		const rows = [rowOf(1, 'Report Q3', 'Alice'), rowOf(2, 'Agenda', 'Alice report')]
		const shown = shownRows({ searchString: 'alice report', sorting: [{ columnId: 1, mode: 'ASC' }] }, rows)
		expect(shown.map(row => row.id)).to.deep.equal([1, 2])
	})

	it('applies only the filters the rows listing cannot express', () => {
		const rows = [rowOf(1, 'Report', 'Alice'), rowOf(2, 'Agenda', 'Bob')]
		const sent = { columnId: 1, operator: { id: 'contains' }, value: 'zzz' }
		// A second filter with the same field and operator does not fit the listing
		const pageOnly = { columnId: 1, operator: { id: 'contains' }, value: 'Agenda' }
		expect(shownRows({ filter: [sent] }, rows).map(row => row.id)).to.deep.equal([1, 2])
		expect(shownRows({ filter: [sent, pageOnly] }, rows).map(row => row.id)).to.deep.equal([2])
	})
})
