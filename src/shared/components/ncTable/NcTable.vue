<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<!--

This is a reusable component. There are no outside dependency's.

Emitted events
==============
edit-row                -> click on edit button in a row
update-selected-rows    -> send an array with selected row IDs
create-row              -> click on create (plus) button
create-column
edit-columns
delete-selected-rows
set-search-string       -> @param string
import                  -> click on import button on tables menu

Props
=====
rows <array>            -> Array with row-objects { "columnId": 1, "value": "some" }
columns <array>         -> Array with column-objects { "id":2, "tableId":1, "title":"Description", ... }
config                  -> config object for the table
  options
    show-create-row [true]
    show-delete-rows [true]
  table
    rows
      show-delete-button [false]
      show-edit-button [true]
      action-buttons-position [right]
      action-button-sticky [true]
    columns
      show-inline-edit-button [true]

Bus events
==========
deselect-all-rows        -> unselect all rows, e.g. after deleting selected rows

-->

<template>
	<div ref="table" class="NcTable" data-cy="ncTable">
		<div class="options row" style="padding-right: calc(var(--default-grid-baseline) * 2);">
			<Options v-model:view-setting="localViewSetting" :rows="getSearchedAndFilteredAndSortedRows" :all-rows="rows" :columns="parsedColumns" :element-id="elementId"
				:layout="layout"
				:view-settings="viewSettings"
				:can-switch-layout="canSwitchLayout"
				:is-view="isView"
				:selected-rows="localSelectedRows"
				:show-options="parsedColumns.length !== 0" :config="config" @create-row="$emit('create-row')"
				@download-filtered-csv="rows => $emit('download-filtered-csv', rows)"
				@set-search-string="str => setSearchString(str)"
				@delete-selected-rows="rowIds => $emit('delete-selected-rows', rowIds)" />
		</div>
		<div class="custom-table row">
			<CustomTable v-if="config.canReadRows || (config.canCreateRows && rows.length > 0)" v-model:view-setting="localViewSetting"
				:layout="layout"
				:view-settings="viewSettings"
				:columns="parsedColumns" :rows="getSearchedAndFilteredAndSortedRows" :is-view="isView" :element-id="elementId"
				:config="config" @create-row="$emit('create-row')"
				@edit-row="rowId => $emit('edit-row', rowId)"
				@copy-row="rowId => $emit('copy-row', rowId)"
				@delete-row="rowId => $emit('delete-row', rowId)"
				@create-column="$emit('create-column')"
				@edit-column="col => $emit('edit-column', col)"
				@delete-column="col => $emit('delete-column', col)"
				@update-selected-rows="rowIds => localSelectedRows = rowIds"
				@download-csv="data => downloadCsv(data, parsedColumns, table)">
				<template #actions>
					<slot name="actions"
						:is-filtered="isFilteredComputed"
						:on-export-filtered="() => $emit('download-filtered-csv', serverPaging ? null : getSearchedAndFilteredAndSortedRows)" />
				</template>
			</CustomTable>
			<NcEmptyContent v-else-if="config.canCreateRows && rows.length === 0"
				:name="emptyStateTitle"
				:description="emptyStateDescription">
				<template #icon>
					<FileDocumentEditOutline v-if="isFormMode" :size="25" />
					<Plus v-else :size="25" />
				</template>
				<template #action>
					<NcButton :aria-label="emptyStateButtonLabel" type="primary"
						@click="$emit('create-row')">
						<template #icon>
							<Plus :size="25" />
						</template>
						{{ emptyStateButtonLabel }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<NcEmptyContent v-else
				:name="t('tables', 'No permissions')"
				:description="t('tables', 'You have no permissions for this table.')">
				<template #icon>
					<Cancel :size="25" />
				</template>
			</NcEmptyContent>
		</div>
	</div>
</template>

<script>

import Options from './sections/Options.vue'
import CustomTable from './sections/CustomTable.vue'
import exportTableMixin from './mixins/exportTableMixin.js'
import { NcEmptyContent, NcButton } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import { useEventBusSubscriptions } from '../../composables/useEventBusSubscriptions.js'
import { parseCol } from './mixins/columnParser.js'
import { AbstractColumn } from './mixins/columnClass.js'
import { translate as t } from '@nextcloud/l10n'
import { searchAndFilterRows, sortRows } from './mixins/rowSearch.js'
import { pageOnlyFilters } from '../../api/rowsListing.js'

export default {
	name: 'NcTable',

	components: { CustomTable, Options, NcButton, NcEmptyContent, Plus, Cancel, FileDocumentEditOutline },

	mixins: [exportTableMixin],

	inject: {
		serverPaging: { default: false },
	},
	props: {
		rows: {
			type: Array,
			default: () => [],
		},
		columns: {
			type: Array,
			default: () => [],
		},
		elementId: {
			type: Number,
			default: null,
		},
		isView: {
			type: Boolean,
			default: true,
		},
		downloadTitle: {
			type: String,
			default: t('tables', 'Download'),
		},
		layout: {
			type: String,
			default: null,
		},
		canSwitchLayout: {
			type: Boolean,
			default: true,
		},
		viewSettings: {
			type: Object,
			default: null,
		},
		viewSetting: {
			type: Object,
			default: null,
		},
		selectedRows: {
			type: Array,
			default: null,
		},
		canReadRows: {
			type: Boolean,
			default: true,
		},
		canCreateRows: {
			type: Boolean,
			default: true,
		},
		canEditRows: {
			type: Boolean,
			default: true,
		},
		canDeleteRows: {
			type: Boolean,
			default: true,
		},
		canCreateColumns: {
			type: Boolean,
			default: true,
		},
		canEditColumns: {
			type: Boolean,
			default: true,
		},
		canDeleteColumns: {
			type: Boolean,
			default: true,
		},
		canDeleteTable: {
			type: Boolean,
			default: true,
		},
		canSelectRows: {
			type: Boolean,
			default: true,
		},
		canHideColumns: {
			type: Boolean,
			default: true,
		},
		canFilter: {
			type: Boolean,
			default: true,
		},
		showActions: {
			type: Boolean,
			default: true,
		},
		isFormMode: {
			type: Boolean,
			default: false,
		},
	},
	emits: [
		'copy-row',
		'create-column',
		'create-row',
		'delete-column',
		'delete-row',
		'delete-selected-rows',
		// The rows to export; null under server paging for every row that matches, which only the server has
		'download-filtered-csv',
		'edit-column',
		'edit-row',
		'update:selectedRows',
		'update:viewSetting',
	],
	setup() {
		return { ...useEventBusSubscriptions() }
	},
	data() {
		return {
			localSelectedRows: [],
			localViewSetting: this.viewSetting ?? {},
			viewerAppAvailable: !!window.OCA?.Viewer?.open,
			table: null,
		}
	},
	computed: {
		config() {
			return {
				canReadRows: this.canReadRows,
				canCreateRows: this.canCreateRows,
				canEditRows: this.canEditRows,
				canDeleteRows: this.canDeleteRows,
				canCreateColumns: this.canCreateColumns,
				canEditColumns: this.canEditColumns,
				canDeleteColumns: this.canDeleteColumns,
				canDeleteTable: this.canDeleteTable,
				canSelectRows: this.canSelectRows,
				canHideColumns: this.canHideColumns,
				canFilter: this.canFilter,
				showActions: this.showActions,
				showPagination: !this.serverPaging,
			}
		},
		parsedColumns() {
			if (this.columns.length && !(this.columns[0] instanceof AbstractColumn)) {
				return this.columns.map(col => parseCol(col))
			}
			return this.columns
		},
		emptyStateTitle() {
			return this.isFormMode ? t('tables', 'This is a public form.') : t('tables', 'Create rows')
		},
		emptyStateDescription() {
			return this.isFormMode ? t('tables', 'You can add one or more replies.') : t('tables', 'You are not allowed to read this table, but you can still create rows.')
		},
		emptyStateButtonLabel() {
			return this.isFormMode ? t('tables', 'Fill form') : t('tables', 'Create row')
		},
		isFilteredComputed() {
			return (this.localViewSetting?.filter?.length > 0) || !!this.localViewSetting?.searchString
		},

		sorting() {
			return this.viewSetting?.sorting
		},
		// What the table applies to its rows itself. Under server paging the server searched,
		// filtered and sorted the page, so only the filters the listing cannot express are left.
		clientViewSetting() {
			if (!this.serverPaging) {
				return this.viewSetting
			}
			const filter = pageOnlyFilters(this.viewSetting?.filter, this.columns)
			return filter.length > 0 ? { filter } : {}
		},
		getSearchedAndFilteredRows() {
			return searchAndFilterRows(this.rows, this.columns, this.clientViewSetting)
		},
		getSearchedAndFilteredAndSortedRows() {
			if (this.serverPaging) {
				return this.getSearchedAndFilteredRows
			}
			return sortRows(this.getSearchedAndFilteredRows, this.columns, this.viewSetting?.presetSorting ?? this.viewSetting?.sorting)
		},
	},
	watch: {
		localSelectedRows() {
			this.$emit('update:selectedRows', this.localSelectedRows)
		},
		localViewSetting() {
			this.$emit('update:viewSetting', this.localViewSetting)
		},
		viewSetting() {
			this.localViewSetting = this.viewSetting
		},
	},
	mounted() {
		this.subscribeToEventBus('tables:selected-rows:deselect', ({ elementId, isView }) => this.deselectRows(elementId, isView))

		if (this.viewerAppAvailable) {
			this.$refs.table.addEventListener('click', function(event) {
				const $img = event.target.closest('.image_container.widget-file img')
				if (!$img) {
					return
				}

				const filePath = decodeURIComponent($img.src.match(/\/dav\/files\/(.+?)\/(.+)/)[2])
				OCA.Viewer.open({ path: filePath, list: [{ filename: filePath }] })
			})
		}
	},
	methods: {
		t,
		deselectRows(elementId, isView) {
			if (parseInt(elementId) === parseInt(this.elementId) && isView === this.isView) {
				this.localSelectedRows = []
			}
		},
		setSearchString(str) {
			this.localViewSetting.searchString = str !== '' ? str : null
			this.localViewSetting = JSON.parse(JSON.stringify(this.localViewSetting))
		},
	},
}
</script>

<style scoped lang="scss">
.options.row {
	width: var(--app-content-width, auto);
	position: sticky;
	top: 60px;
	inset-inline-start: 0;
	z-index: 15;
	background-color: var(--color-main-background);
	padding-top: 4px; // fix to show buttons completely
	padding-bottom: 4px; // to make it nice with the padding-top
}

.custom-table.row {
	width: var(--app-content-width, 100%);
	min-width: 0;
}

.custom-table.row > * {
	width: 100%;
	min-width: 0;
}
</style>

<style lang="scss" scoped>
.image_container.widget-file {
	height: auto !important;
}

.image_container.widget-file img {
	cursor: pointer !important;
}
</style>
