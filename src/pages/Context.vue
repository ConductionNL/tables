<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row main-context-view">
		<ApplicationShell v-if="loading || notFound || activeContext"
			:loading="loading"
			:application="notFound ? null : activeContext">
			<div class="content context">
				<div class="row first-row">
					<h1 class="context__title" data-cy="context-title">
						<NcIconSvgWrapper :svg="icon" :size="32" style="display: inline-block;" />&nbsp; {{
							activeContext.name }}
					</h1>
				</div>
				<div class="row space-L context__description">
					{{ activeContext.description }}
				</div>
				<ContextPageBar :context="activeContext"
					:selected-page-id="selectedPageId"
					:panel-id="pagePanelId"
					:can-manage="canManage"
					@select="openPage"
					@add-page="openPageForm(null)" />
			</div>

			<div :id="pagePanelId"
				role="tabpanel"
				:aria-labelledby="selectedPageId !== null ? pageTabId(selectedPageId) : undefined">
				<DetailPageHeader v-if="activePage && detailRow && !detailRowMissing"
					:title="detailRowTitle"
					:status="detailRowStatus"
					:can-share="canShareDetailTable"
					:can-delete="canDeleteDetailRow"
					:can-manage="canManage"
					:lock-state="lockState"
					:table-route="detailTableRoute"
					:sidebar-open="rowSidebarOpen"
					@back="goBackToList"
					@share="shareDetailTable"
					@lock="$refs.rowLock?.take()"
					@unlock="$refs.rowLock?.release()"
					@copy-link="copyRowLink"
					@edit-sidebar="sidebarEditorOpen = true"
					@delete="deleteDetailRow"
					@toggle-sidebar="toggleRowSidebar" />
				<DetailSidebarEditor v-if="sidebarEditorOpen && activePage"
					:context-id="activeContextId"
					:page-id="activePage.id"
					:sidebar="activePage.sidebar ?? null"
					:columns="detailRowOfPage ? getColumns(false, detailRowOfPage.tableId) : []"
					@saved="activePage = { ...activePage, sidebar: $event }"
					@close="closeSidebarEditor" />
				<DetailRowLock v-if="activePage && detailRow && !detailRowMissing && detailRowOfPage"
					ref="rowLock"
					:show-buttons="false"
					:table-id="detailRowOfPage.tableId"
					:row-id="detailRowOfPage.rowId"
					:can-update="canUpdateDetailRow"
					:can-manage="canManageDetailTable"
					@state="state => lockState = state" />
				<template v-if="openNodeRelId !== null">
					<DataWidget v-if="openNode"
						:key="'node-' + openNodeRelId"
						class="context__node"
						data-cy="contextNode"
						:target="openNode" />
					<ErrorMessage v-else :message="t('tables', 'This table or view is not part of this application')" />
				</template>
				<SettingsPage v-else-if="activePage && isSettingsPage(activePage)"
					:key="'settings-' + activePage.id"
					:context="activeContext"
					:page="activePage"
					:can-edit="canManage" />
				<ErrorMessage v-else-if="activePage && detailRowMissing" :message="t('tables', 'This row could not be found')" />
				<div v-else-if="activePage && isFormPage(activePage)">
					<FormShareLink v-if="canManage"
						:key="'share-' + activePage.id"
						:context-id="activeContextId"
						:page-id="activePage.id"
						:form="activePage.form"
						:table-id="tableIdOfNode(activePage.nodeRelId)" />
					<FormPage :key="'form-' + activePage.id"
						:context="activeContext"
						:page="activePage"
						@open-row="openCreatedRow" />
				</div>
				<ListPage v-else-if="activePage && isListPage(activePage)"
					:key="activePage.id"
					:context="activeContext"
					:page="activePage"
					:can-edit="canManage"
					@edit-details="openPageForm"
					@delete="deletePage"
					@saved="page => activePage = page" />
				<ApplicationPageRenderer v-else-if="activePage"
					ref="gridPage"
					:key="activePage.id"
					:context="activeContext"
					:page="activePage"
					:can-edit="canManage"
					:detail-row="detailRowOfPage"
					@saved="page => activePage = page"
					@edit-details="openPageForm"
					@delete="deletePage" />
				<div v-else-if="pageLoading" class="icon-loading" />
				<ErrorMessage v-else :message="t('tables', 'This page could not be found')" />
			</div>
		</ApplicationShell>

		<ErrorMessage v-else-if="errorMessage" :message="errorMessage" />

		<ContextPageForm :show-modal="pageFormOpen"
			:page="pageBeingEdited"
			:nodes="activeContext?.nodes ?? {}"
			:pending="pageFormPending"
			@close="closePageForm"
			@submit="submitPageForm" />
		<MainModals />
	</div>
</template>

<script>
import MainModals from '../modules/modals/Modals.vue'
import { mapState, mapActions } from 'pinia'
import { NcIconSvgWrapper } from '@nextcloud/vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { CLOSE_ROW_ACTIVITY, OPEN_ROW_ACTIVITY, ROW_ACTIVITY_CLOSED } from '../modules/detail/DetailRowSidebar.vue'
import DetailPageHeader from '../modules/detail/DetailPageHeader.vue'
import DetailRowLock from '../modules/detail/DetailRowLock.vue'
import DetailSidebarEditor from '../modules/detail/DetailSidebarEditor.vue'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW } from '../shared/constants.ts'
import svgHelper from '../shared/components/ncIconPicker/mixins/svgHelper.js'
import { useTablesStore } from '../store/store.js'
import ErrorMessage from '../modules/main/partials/ErrorMessage.vue'
import ContextPageBar from '../modules/grid/ContextPageBar.vue'
import SettingsPage from '../modules/settings/SettingsPage.vue'
import FormPage from '../modules/form/FormPage.vue'
import FormShareLink from '../modules/form/FormShareLink.vue'
import ListPage from '../modules/grid/ListPage.vue'
import ApplicationPageRenderer from '../modules/application/ApplicationPageRenderer.vue'
import ApplicationShell from '../modules/application/ApplicationShell.vue'
import ContextPageForm from '../modules/modals/ContextPageForm.vue'
import { contextPages, detailPageForTable, detailRowTarget, isDetailPage, isFormPage, isListPage, isSettingsPage, isStartPage, nodeTarget, pageTabId, pageTitle, rowTitle } from '../modules/grid/gridLayout.js'
import DataWidget from '../modules/grid/widgets/DataWidget.vue'
import { useDataStore } from '../store/data.js'
import permissionsMixin from '../shared/components/ncTable/mixins/permissionsMixin.js'
import displayError, { getNotFoundError, getGenericLoadError } from '../shared/utils/displayError.js'
import { getDialogBuilder } from '@nextcloud/dialogs'

export default {
	components: {
		DataWidget,
		MainModals,
		DetailPageHeader,
		DetailRowLock,
		DetailSidebarEditor,
		NcIconSvgWrapper,
		ErrorMessage,
		ContextPageBar,
		FormPage,
		FormShareLink,
		ListPage,
		SettingsPage,
		ApplicationPageRenderer,
		ApplicationShell,
		ContextPageForm,
	},

	mixins: [svgHelper, permissionsMixin],

	data() {
		return {
			loading: true,
			// the application does not exist or the user may not open it
			notFound: false,
			icon: null,
			context: null,
			errorMessage: null,
			loadedSignature: null,
			isReloading: false,
			loadedContextId: null,
			reloadPending: false,
			activePage: null,
			pageLoading: false,
			pageFormOpen: false,
			sidebarEditorOpen: false,
			pageFormPending: false,
			pagePanelId: 'context-page-panel',
			pageBeingEdited: null,
			detailRow: null,
			detailRowMissing: false,
			// What the row lock offers, shown in the more menu of the detail page
			lockState: { canTake: false, lockedByMe: false, canBreak: false, holder: '' },
			rowSidebarOpen: false,
		}
	},

	computed: {
		...mapState(useTablesStore, ['contexts', 'activeContextId', 'activeContext', 'tables']),
		...mapState(useDataStore, ['getColumns']),
		// The node relation of a table or view of the application that a menu item opened, else null
		openNodeRelId() {
			const node = this.$route.query?.node
			return !this.$route.params.pageId && typeof node === 'string' && /^\d+$/.test(node) ? parseInt(node) : null
		},
		// The table or view the application shows in place of a page, as {type, id}
		openNode() {
			return this.openNodeRelId === null ? null : nodeTarget(this.activeContext?.nodes?.[this.openNodeRelId])
		},
		// The page shown: the grid page in the route, else the start page; none while a table or view is open
		selectedPageId() {
			if (this.$route.params.pageId) {
				return parseInt(this.$route.params.pageId)
			}
			if (this.openNodeRelId !== null) {
				return null
			}
			return contextPages(this.activeContext).find(isStartPage)?.id ?? null
		},
		canManage() {
			return this.canManageContext(this.activeContext)
		},
		// The row the shown detail page is open on, as {tableId, rowId}; null on any other page.
		// It follows the loaded row, not the route, so a new row address is only read from the
		// table of the page it belongs to.
		detailRowOfPage() {
			if (!this.detailRow) {
				return null
			}
			const target = detailRowTarget(this.activePage, this.activeContext?.nodes, this.detailRow.id)
			return target?.tableId === this.detailRow.tableId ? target : null
		},
		// Readers get no lock button: taking a lock needs the right to change the row
		canUpdateDetailRow() {
			const tableId = this.detailRowOfPage?.tableId
			const table = this.tables.find(table => table.id === tableId)
			return !!table && this.canUpdateData(table)
		},
		// Managers of the table may release a lock someone else holds
		canManageDetailTable() {
			const tableId = this.detailRowOfPage?.tableId
			const table = this.tables.find(table => table.id === tableId)
			return !!table && this.canManageTable(table)
		},
		detailTable() {
			const tableId = this.detailRowOfPage?.tableId
			return this.tables.find(table => table.id === tableId) ?? null
		},
		canShareDetailTable() {
			return !!this.detailTable && this.canShareElement(this.detailTable)
		},
		canDeleteDetailRow() {
			return !!this.detailTable && this.canDeleteData(this.detailTable)
		},
		// The row in its table, for those who may open the table itself
		detailTableRoute() {
			return this.detailTable && this.detailRowOfPage && !this.detailTable.isShared
				? { name: 'tableRow', params: { tableId: this.detailRowOfPage.tableId, rowId: this.detailRowOfPage.rowId } }
				: null
		},
		// The status of the row: the label of the first single selection column of its table
		detailRowStatus() {
			if (!this.detailRow) {
				return ''
			}
			const column = this.getColumns(false, this.detailRow.tableId).find(candidate => candidate.type === 'selection' && typeof candidate.getValueString === 'function')
			const cell = column ? (this.detailRow.data ?? []).find(entry => entry?.columnId === column.id) : null
			return cell && cell.value !== null && cell.value !== '' ? String(column.getValueString(cell) ?? '') : ''
		},
		// The header of a detail page names its row by the table's card title column
		detailRowTitle() {
			if (!this.detailRow) {
				return ''
			}
			const tableId = this.detailRow.tableId
			const table = this.tables.find(table => table.id === tableId)
			return rowTitle(this.detailRow, this.getColumns(false, tableId), table?.viewSettings?.cardTitleSource)
		},
	},

	watch: {

		activeContext: {
			handler() {
				if (this.errorMessage && this.loadedContextId === this.activeContextId) {
					// Already showing an error, don't redirect
					return
				}
				const signature = this.contextSignature()
				if (signature === this.loadedSignature) {
					return
				}
				this.loadedSignature = signature
				this.reload()
			},
		},
		// Another application loads its page itself, when it is loaded
		$route(to, from) {
			if (to.params.contextId !== from.params.contextId) {
				return
			}
			if (to.params.pageId !== from.params.pageId || to.query.node !== from.query.node) {
				this.loadActivePage()
			} else if (to.params.rowId !== from.params.rowId) {
				this.loadDetailRow()
			}
		},
		'context.iconName': {
			async handler(value) {
				this.icon = value ? await this.getContextIcon(value) : ''
			},
			immediate: true,
		},
	},

	created() {
		// Counts the page loads, so a load that a newer one overtook leaves the page alone
		this.pageRequest = 0
		subscribe(ROW_ACTIVITY_CLOSED, this.onRowSidebarClosed)
	},

	async mounted() {
		if (loadState('tables', 'contextId', null) === null) {
			emit('toggle-navigation', {
				open: false,
			})
		}
		await this.reload()
	},

	beforeUnmount() {
		unsubscribe(ROW_ACTIVITY_CLOSED, this.onRowSidebarClosed)
		emit(CLOSE_ROW_ACTIVITY)
	},

	methods: {
		pageTabId,
		isFormPage,
		isListPage,
		isSettingsPage,
		pageTitle,
		/**
		 * @param {number|null} nodeRelId a node of the application
		 * @return {number|null} the id of the table behind the node, or null when it is no table
		 */
		tableIdOfNode(nodeRelId) {
			const node = this.activeContext?.nodes?.[nodeRelId]
			return node && parseInt(node.node_type) === NODE_TYPE_TABLE ? parseInt(node.node_id) : null
		},
		// The editor opened from the more menu, whose item is gone by now, so focus returns to the menu
		closeSidebarEditor() {
			this.sidebarEditorOpen = false
			this.$nextTick(() => setTimeout(() => document.querySelector('[data-cy="detailPageMore"] button')?.focus()))
		},
		onRowSidebarClosed() {
			this.rowSidebarOpen = false
		},
		toggleRowSidebar() {
			if (this.rowSidebarOpen) {
				emit(CLOSE_ROW_ACTIVITY)
				this.rowSidebarOpen = false
			} else {
				this.openRowActivity()
			}
		},
		// Back to the list the row was opened from, or to the application's start page
		goBackToList() {
			if (window.history.state?.back) {
				this.$router.back()
			} else {
				this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			}
		},
		shareDetailTable() {
			useTablesStore().setActiveTableId(this.detailRowOfPage.tableId)
			emit('tables:sidebar:sharing', { open: true, tab: 'sharing' })
		},
		async copyRowLink() {
			try {
				await navigator.clipboard.writeText(window.location.href)
				showSuccess(t('tables', 'Link copied'))
			} catch (e) {
				showError(t('tables', 'The link could not be copied'))
			}
		},
		async deleteDetailRow() {
			const target = this.detailRowOfPage
			if (!target) {
				return
			}
			let confirmed = false
			try {
				await getDialogBuilder(t('tables', 'Delete this row?'))
					.setText(t('tables', '"{title}" is deleted for everyone who can see it.', { title: this.detailRowTitle }, undefined, { escape: false }))
					.setSeverity('warning')
					.addButton({ label: t('tables', 'Cancel'), callback: () => {} })
					.addButton({ label: t('tables', 'Delete'), variant: 'error', callback: () => { confirmed = true } })
					.build()
					.show()
			} catch {
				// Closing the dialog keeps the row
			}
			if (confirmed && await useDataStore().removeRow({ rowId: target.rowId, isView: false, elementId: target.tableId })) {
				this.goBackToList()
			}
		},
		...mapActions(useDataStore, ['loadRowFromBE', 'loadColumnsFromBE']),
		...mapActions(useTablesStore, ['loadContext', 'loadContextTable', 'loadContextView', 'loadContextPage', 'createContextPage', 'updateContextPage', 'setContextPageGroups', 'deleteContextPage']),
		contextSignature() {
			const ctx = this.activeContext
			return ctx ? `${ctx.id}:${Object.keys(ctx.nodes || {}).sort().join(',')}` : null
		},
		/**
		 * Shows that the application does not exist or may not be opened. The message keeps
		 * the watcher from loading the same application again.
		 */
		showNotFound() {
			this.notFound = true
			this.errorMessage = getNotFoundError('application')
		},
		async reload() {
			if (!this.activeContextId) {
				return
			}

			// A reload asked for while one runs follows it, so it sees the latest application
			if (this.isReloading) {
				this.reloadPending = true
				return
			}
			this.isReloading = true
			// The same application is refreshed in place, so an edit of its page goes on;
			// another one starts without the page and the error of the previous one
			if (this.loadedContextId !== this.activeContextId) {
				this.loadedContextId = this.activeContextId
				this.activePage = null
				this.errorMessage = null
				this.notFound = false
			}
			if (!this.context || parseInt(this.context.id) !== parseInt(this.activeContextId) || this.errorMessage) {
				this.loading = true
			}

			try {
				await this.loadContext({ id: this.activeContextId })
				const index = this.contexts.findIndex(c => parseInt(c.id) === parseInt(this.activeContextId))
				this.context = this.contexts[index]

				if (!this.context) {
					this.showNotFound()
					return
				}
				this.notFound = false

				this.loadedSignature = this.contextSignature()

				this.icon = await this.getContextIcon(this.activeContext.iconName)

				await this.loadActivePage()
			} catch (e) {
				if (e.message === 'NOT_FOUND' || e?.response?.status === 403) {
					this.showNotFound()
				} else {
					this.errorMessage = getGenericLoadError('application')
					displayError(e, this.errorMessage)
				}
			} finally {
				this.loading = false
				this.isReloading = false
			}

			if (this.reloadPending) {
				this.reloadPending = false
				await this.reload()
			}
		},
		/**
		 * Loads the page shown with its widgets, and the tables and views of the application
		 * so data widgets can show their titles.
		 */
		async loadActivePage() {
			const pageId = this.selectedPageId
			if (pageId === null) {
				// A page read that is still running is not shown any more
				++this.pageRequest
				this.pageLoading = false
				this.activePage = null
				if (this.openNodeRelId !== null) {
					await this.loadApplicationNodes()
				}
				return
			}
			// The page shown stays until the next one is loaded, so its edit mode keeps its
			// draft and its widgets do not mount again for nothing
			this.pageLoading = true
			const request = ++this.pageRequest
			try {
				const page = await this.loadContextPage({ contextId: this.activeContextId, pageId })
				if (request === this.pageRequest && pageId === this.selectedPageId) {
					this.activePage = page
					await this.loadDetailRow()
				}
			} catch (e) {
				if (request !== this.pageRequest) {
					return
				}
				if (e?.response?.status !== 404) {
					displayError(e, t('tables', 'Could not load the page.'))
				} else {
					this.activePage = null
				}
			} finally {
				if (request === this.pageRequest) {
					this.pageLoading = false
				}
			}
			if (request === this.pageRequest) {
				await this.loadApplicationNodes()
			}
		},
		openRowActivity() {
			const target = this.detailRowOfPage
			if (!target) {
				return
			}
			this.rowSidebarOpen = true
			emit(OPEN_ROW_ACTIVITY, {
				tableId: target.tableId,
				rowId: target.rowId,
				title: this.detailRowTitle,
				row: this.detailRow,
				columns: this.getColumns(false, target.tableId),
				context: this.activeContext,
				sidebar: this.activePage?.sidebar ?? null,
				tab: 'activity',
			})
		},
		/**
		 * Reads the row a detail page shows. A detail page opened on a row the user cannot read,
		 * or without a row by someone who cannot change the application, shows that the row
		 * could not be found.
		 */
		async loadDetailRow() {
			const page = this.activePage
			if (!isDetailPage(page)) {
				this.detailRow = null
				this.detailRowMissing = false
				return
			}
			const target = detailRowTarget(page, this.activeContext?.nodes, this.$route.params.rowId)
			const row = target ? await this.loadRowFromBE(target) : null
			if (row) {
				// The columns name the row in the header
				await this.loadColumnsFromBE({ view: null, tableId: target.tableId }).catch(() => false)
			}
			if (page !== this.activePage) {
				return
			}
			this.detailRow = row
			// Without a row in the route, a builder sees the page to lay it out
			this.detailRowMissing = target || !this.canManage ? row === null : false
		},
		/**
		 * Puts the tables and views of the application in the store, without their rows.
		 */
		async loadApplicationNodes() {
			for (const node of Object.values(this.activeContext?.nodes ?? {})) {
				try {
					if (parseInt(node.node_type) === NODE_TYPE_TABLE) {
						await this.loadContextTable({ id: node.node_id })
					} else if (parseInt(node.node_type) === NODE_TYPE_VIEW) {
						await this.loadContextView({ id: node.node_id })
					}
				} catch {
					// A table or view that cannot be loaded is shown by id in the widget dialog
				}
			}
		},
		/**
		 * Opens a row a form page created: on the detail page of its table in this
		 * application, else on its table.
		 *
		 * @param {{tableId: number, rowId: number}} created the table and id of the new row
		 */
		openCreatedRow({ tableId, rowId }) {
			const detailPage = detailPageForTable(this.activeContext, tableId)
			if (detailPage) {
				this.$router.push({ name: 'contextPageRow', params: { contextId: this.activeContextId, pageId: detailPage.id, rowId } })
			} else {
				this.$router.push({ path: '/table/' + tableId + '/row/' + rowId })
			}
		},
		/**
		 * Opens a page from the page bar.
		 *
		 * @param {object} page a page of the application
		 */
		openPage(page) {
			if (isStartPage(page)) {
				this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			} else {
				this.$router.push({ name: 'contextPage', params: { contextId: this.activeContextId, pageId: page.id } })
			}
		},
		/**
		 * @param {object|null} page the grid page to edit, or null to add one
		 */
		openPageForm(page) {
			this.pageBeingEdited = page
			this.pageFormOpen = true
		},
		closePageForm() {
			if (this.pageBeingEdited) {
				this.$refs.gridPage?.focusPageActions()
			}
			this.pageFormOpen = false
			this.pageBeingEdited = null
		},
		/**
		 * Adds a page and opens it, or saves the details of the page being edited.
		 *
		 * @param {{title: string, icon: string, slug?: string, description: string, pageType?: string, nodeRelId?: number}} data the page fields
		 * @param {string[]|undefined} groups the groups that see the page, when they changed
		 */
		async submitPageForm(data, groups) {
			const editing = this.pageBeingEdited
			this.pageFormPending = true
			let page
			try {
				page = editing
					? await this.updateContextPage({ contextId: this.activeContextId, pageId: editing.id, data })
					: await this.createContextPage({ contextId: this.activeContextId, data })
				if (page && editing && groups !== undefined) {
					page = await this.setContextPageGroups({ contextId: this.activeContextId, pageId: editing.id, groups })
				}
			} finally {
				this.pageFormPending = false
			}
			if (!page) {
				return
			}
			this.closePageForm()
			if (editing) {
				this.activePage = page
				return
			}
			await this.$router.push({ name: 'contextPage', params: { contextId: this.activeContextId, pageId: page.id } })
		},
		/**
		 * Deletes a grid page after confirmation and goes back to the start page.
		 *
		 * @param {object} page the page to delete
		 */
		async deletePage(page) {
			let confirmed = false
			try {
				await getDialogBuilder(t('tables', 'Delete page'))
					.setText(t('tables', 'Delete the page "{title}" and its widgets? The tables and views stay in the application.', { title: pageTitle(page) }, undefined, { escape: false }))
					.setSeverity('warning')
					.addButton({ label: t('tables', 'Cancel'), callback: () => {} })
					.addButton({ label: t('tables', 'Delete page'), variant: 'error', callback: () => { confirmed = true } })
					.build()
					.show()
			} catch {
				// Closing the dialog keeps the page
			}
			if (confirmed && await this.deleteContextPage({ contextId: this.activeContextId, pageId: page.id })) {
				await this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			}
		},
	},
}

</script>

<style scoped lang="scss">
.context {
	.row.first-row {
		position: sticky;
		inset-inline-start: 0;
		top: 0;
		z-index: 15;
		background-color: var(--color-main-background);
		width: var(--app-content-width, 100%);
	}

	&__title {
		display: inline-flex;
	}

	&__description {
		margin: calc(3 * var(--default-grid-baseline, 4px));
		max-width: 790px;
		// Lines up with the page tabs and the widget texts
		margin-inline-start: calc(32px + 3 * var(--default-grid-baseline));
	}

	&:deep(.icon-vue) {
		min-width: 32px;
		min-height: 32px;
	}
}

:deep(h1) {
	font-size: unset;
	font-size: revert;
}

// On a phone the title and description leave the first screen to the page's content
@media only screen and (max-width: 512px) {
	.context {
		&__title {
			align-items: center;
			margin-block: var(--default-grid-baseline);
			font-size: 20px;
			line-height: 1.3;
			overflow-wrap: anywhere;
		}

		&__description {
			margin: 0 calc(2 * var(--default-grid-baseline)) calc(2 * var(--default-grid-baseline));
			overflow-wrap: anywhere;
		}
	}
}
</style>
