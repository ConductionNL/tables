<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-widget" data-cy="rowWidget">
		<p v-if="!target" class="row-widget__empty" data-cy="rowWidgetNoRow">
			{{ editable ? t('tables', 'Shows the row a detail page is open on') : t('tables', 'No row to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="row-widget__loading" />
		<p v-else-if="!row" class="row-widget__empty">
			{{ t('tables', 'This row could not be found') }}
		</p>
		<dl v-else class="row-widget__list">
			<div v-for="item in items" :key="item.key" class="row-widget__item">
				<dt>{{ item.label }}</dt>
				<dd>
					<TableCellContact v-if="item.contact" :column="item.column" :value="item.raw" />
					<template v-else>
						{{ item.value || '–' }}
					</template>
				</dd>
			</div>
		</dl>
	</div>
</template>

<script>
import { NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState } from 'pinia'
import { useDataStore } from '../../../store/data.js'
import TableCellContact from '../../../shared/components/ncTable/partials/TableCellContact.vue'
import { ColumnTypes } from '../../../shared/components/ncTable/mixins/columnHandler.js'
import { rowFields, rowMetadata } from '../gridLayout.js'

/**
 * Shows the fields or the metadata of the row a detail page is open on.
 */
export default {
	name: 'RowWidget',
	components: {
		NcLoadingIcon,
		TableCellContact,
	},
	inject: {
		gridDetailRow: { default: () => () => null },
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// The prompt that explains the widget only shows while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			loading: false,
			row: null,
		}
	},
	computed: {
		...mapState(useDataStore, ['getColumns']),
		target() {
			return this.gridDetailRow()
		},
		targetKey() {
			return this.target ? this.target.tableId + ':' + this.target.rowId : null
		},
		items() {
			if (this.settings.part === 'metadata') {
				return rowMetadata(this.row)
			}
			const columns = this.getColumns(false, this.target.tableId) ?? []
			const cells = new Map((this.row?.data ?? []).map(cell => [cell.columnId, cell.value]))
			// A contact is looked up as the viewer sees it, so one they may not see says so
			return rowFields(this.row, columns).map((item, index) => {
				const column = columns.filter(candidate => candidate.id > 0)[index]
				const raw = cells.get(column?.id)
				return column?.type === ColumnTypes.TextContact && raw ? { ...item, contact: true, column, raw } : item
			})
		},
	},
	watch: {
		targetKey: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		...mapActions(useDataStore, ['loadRowFromBE']),
		/**
		 * Reads the row the detail page is open on.
		 */
		async load() {
			const target = this.target
			if (!target) {
				this.row = null
				this.loading = false
				return
			}
			const key = this.targetKey
			this.loading = true
			const row = await this.loadRowFromBE(target)
			// A load that a newer row overtook leaves the state alone
			if (key === this.targetKey) {
				this.row = row
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-widget {
	height: 100%;
	overflow: auto;
	padding: calc(3 * var(--default-grid-baseline));

	&__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: grid;
		gap: var(--default-grid-baseline);
		margin: 0;
	}

	// A label and its value share a line where the widget is wide enough, so its default height shows every value
	&__item {
		display: flex;
		flex-wrap: wrap;
		column-gap: calc(2 * var(--default-grid-baseline));
	}

	&__item dt {
		flex: 0 0 10em;
		color: var(--color-text-maxcontrast);
	}

	&__item dd {
		flex: 1 1 12em;
		min-width: 0;
		margin: 0;
		overflow-wrap: anywhere;
	}
}
</style>
