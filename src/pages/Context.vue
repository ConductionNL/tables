<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row main-context-view">
		<div v-if="loading" class="icon-loading loading-placeholder" />

		<div v-else-if="activeContext">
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
				<NcBreadcrumbs v-if="activePage && detailRow && !detailRowMissing"
					class="context__breadcrumbs"
					data-cy="detailPageBreadcrumbs">
					<NcBreadcrumb :name="activeContext.name" :to="{ name: 'context', params: { contextId: activeContextId } }" />
					<NcBreadcrumb :name="pageTitle(activePage)" :to="{ name: 'contextPage', params: { contextId: activeContextId, pageId: activePage.id } }" />
					<NcBreadcrumb :name="detailRowTitle" data-cy="detailPageRowTitle" />
					<template #actions>
						<NcButton variant="secondary"
							:aria-label="isMobile ? t('tables', 'Activity') : undefined"
							data-cy="detailPageActivity"
							@click="openRowActivity">
							<template #icon>
								<LightningBoltOutline :size="20" />
							</template>
							<template v-if="!isMobile" #default>
								{{ t('tables', 'Activity') }}
							</template>
						</NcButton>
						<NcButton v-if="canManage"
							variant="secondary"
							:aria-label="isMobile ? t('tables', 'Sidebar') : undefined"
							data-cy="detailPageSidebarEditor"
							@click="sidebarEditorOpen = true">
							<template #icon>
								<DockRight :size="20" />
							</template>
							<template v-if="!isMobile" #default>
								{{ t('tables', 'Sidebar') }}
							</template>
						</NcButton>
					</template>
				</NcBreadcrumbs>
				<DetailSidebarEditor v-if="sidebarEditorOpen && activePage"
					:context-id="activeContextId"
					:page-id="activePage.id"
					:sidebar="activePage.sidebar ?? null"
					:columns="detailRowOfPage ? getColumns(false, detailRowOfPage.tableId) : []"
					@saved="activePage = { ...activePage, sidebar: $event }"
					@close="sidebarEditorOpen = false" />
				<DetailRowLock v-if="activePage && detailRow && !detailRowMissing && detailRowOfPage"
					:table-id="detailRowOfPage.tableId"
					:row-id="detailRowOfPage.rowId"
					:can-update="canUpdateDetailRow"
					:can-manage="canManageDetailTable" />
				<SettingsPage v-if="activePage && activePage.pageType === PAGE_TYPE_SETTINGS"
					:key="'settings-' + activePage.id"
					:context="activeContext"
					:page="activePage"
					:can-edit="canManage" />
				<ErrorMessage v-else-if="activePage && detailRowMissing" :message="t('tables', 'This row could not be found')" />
				<div v-else-if="activePage && activePage.pageType === pageTypeForm">
					<FormShareLink v-if="canManage"
						:key="'share-' + activePage.id"
						:context-id="activeContextId"
						:page-id="activePage.id" />
					<FormPage :key="'form-' + activePage.id"
						:context="activeContext"
						:page="activePage"
						@open-row="openCreatedRow" />
				</div>
				<GridPage v-else-if="activePage"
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
		</div>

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
import { NcBreadcrumb, NcBreadcrumbs, NcButton, NcIconSvgWrapper } from '@nextcloud/vue'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import LightningBoltOutline from 'vue-material-design-icons/LightningBoltOutline.vue'
import { CLOSE_ROW_ACTIVITY, OPEN_ROW_ACTIVITY } from '../modules/detail/DetailRowSidebar.vue'
import DetailRowLock from '../modules/detail/DetailRowLock.vue'
import DetailSidebarEditor from '../modules/detail/DetailSidebarEditor.vue'
import DockRight from 'vue-material-design-icons/DockRight.vue'
import { emit } from '@nextcloud/event-bus'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW } from '../shared/constants.ts'
import svgHelper from '../shared/components/ncIconPicker/mixins/svgHelper.js'
import { useTablesStore } from '../store/store.js'
import ErrorMessage from '../modules/main/partials/ErrorMessage.vue'
import ContextPageBar from '../modules/grid/ContextPageBar.vue'
import GridPage from '../modules/grid/GridPage.vue'
import SettingsPage from '../modules/settings/SettingsPage.vue'
import FormPage from '../modules/form/FormPage.vue'
import FormShareLink from '../modules/form/FormShareLink.vue'
import ContextPageForm from '../modules/modals/ContextPageForm.vue'
import { PAGE_TYPE_FORM, PAGE_TYPE_SETTINGS, contextPages, detailPageForTable, detailRowTarget, isDetailPage, isStartPage, pageTabId, pageTitle, rowTitle } from '../modules/grid/gridLayout.js'
import { useDataStore } from '../store/data.js'
import permissionsMixin from '../shared/components/ncTable/mixins/permissionsMixin.js'
import displayError, { getNotFoundError, getGenericLoadError } from '../shared/utils/displayError.js'
import { getDialogBuilder } from '@nextcloud/dialogs'

export default {
	components: {
		MainModals,
		NcBreadcrumb,
		NcBreadcrumbs,
		NcButton,
		LightningBoltOutline,
		DetailRowLock,
		DetailSidebarEditor,
		DockRight,
		NcIconSvgWrapper,
		ErrorMessage,
		ContextPageBar,
		GridPage,
		FormPage,
		FormShareLink,
		SettingsPage,
		ContextPageForm,
	},

	mixins: [svgHelper, permissionsMixin],

	setup() {
		// On a phone the header buttons show only their icon, so the row title keeps its room
		return { isMobile: useIsMobile() }
	},

	data() {
		return {
			PAGE_TYPE_SETTINGS,
			pageTypeForm: PAGE_TYPE_FORM,
			loading: true,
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
		}
	},

	computed: {
		...mapState(useTablesStore, ['contexts', 'activeContextId', 'activeContext', 'tables']),
		...mapState(useDataStore, ['getColumns']),
		// The page shown: the grid page in the route, else the start page
		selectedPageId() {
			if (this.$route.params.pageId) {
				return parseInt(this.$route.params.pageId)
			}
			return contextPages(this.activeContext).find(isStartPage)?.id ?? null
		},
		canManage() {
			return this.ownsContext(this.activeContext)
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
			if (to.params.pageId !== from.params.pageId) {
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
	},

	async mounted() {
		emit('toggle-navigation', {
			open: false,
		})
		await this.reload()
	},

	beforeUnmount() {
		emit(CLOSE_ROW_ACTIVITY)
	},

	methods: {
		pageTabId,
		pageTitle,
		...mapActions(useDataStore, ['loadRowFromBE', 'loadColumnsFromBE']),
		...mapActions(useTablesStore, ['loadContext', 'loadContextTable', 'loadContextView', 'loadContextPage', 'createContextPage', 'updateContextPage', 'setContextPageGroups', 'deleteContextPage']),
		contextSignature() {
			const ctx = this.activeContext
			return ctx ? `${ctx.id}:${Object.keys(ctx.nodes || {}).sort().join(',')}` : null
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
			}
			if (!this.context || parseInt(this.context.id) !== parseInt(this.activeContextId) || this.errorMessage) {
				this.loading = true
			}

			try {
				await this.loadContext({ id: this.activeContextId })
				const index = this.contexts.findIndex(c => parseInt(c.id) === parseInt(this.activeContextId))
				this.context = this.contexts[index]

				if (!this.context) {
					this.errorMessage = t('tables', 'This application could not be found')
					return
				}

				this.loadedSignature = this.contextSignature()

				this.icon = await this.getContextIcon(this.activeContext.iconName)

				await this.loadActivePage()
			} catch (e) {
				if (e.message === 'NOT_FOUND') {
					this.errorMessage = getNotFoundError('application')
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
		/**
		 * Reads the row a detail page shows. A detail page opened on a row the user cannot read,
		 * or without a row by someone who cannot change the application, shows that the row
		 * could not be found.
		 */
		openRowActivity() {
			const target = this.detailRowOfPage
			if (!target) {
				return
			}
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
		 * Opens a page from the page bar.
		 *
		 * @param {object} page a page of the application
		 */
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
.context__breadcrumbs {
	margin-inline: calc(2 * var(--default-grid-baseline));
	margin-block-end: calc(2 * var(--default-grid-baseline));
}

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
