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
		<RowTagsCard v-else-if="settings.part === 'tags'"
			:table-id="target.tableId"
			:row-id="target.rowId"
			:editable="canEditRow" />
		<RowNextStepCard v-else-if="settings.part === 'nextStep'"
			:checklist="settings.checklist || ''"
			:action-label="settings.actionLabel || ''"
			:action-url="settings.actionUrl || ''" />
		<dl v-else class="row-widget__list">
			<div v-for="item in items" :key="item.key" class="row-widget__item">
				<dt>{{ item.label }}</dt>
				<dd>{{ item.value || '–' }}</dd>
			</div>
		</dl>
	</div>
</template>

<script>
import { NcLoadingIcon } from '@nextcloud/vue'
import { mapActions, mapState } from 'pinia'
import { useDataStore } from '../../../store/data.js'
import { useTablesStore } from '../../../store/store.js'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import RowNextStepCard from './RowNextStepCard.vue'
import RowTagsCard from './RowTagsCard.vue'
import { rowFields, rowMetadata } from '../gridLayout.js'

/**
 * Shows the fields, the metadata, the tags or the next step of the row a detail page is open on.
 */
export default {
	name: 'RowWidget',
	components: {
		NcLoadingIcon,
		RowNextStepCard,
		RowTagsCard,
	},
	mixins: [permissionsMixin],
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
		...mapState(useTablesStore, ['tables']),
		canEditRow() {
			const table = this.tables.find(table => table.id === this.target?.tableId)
			return table ? this.canUpdateData(table) : false
		},
		target() {
			return this.gridDetailRow()
		},
		targetKey() {
			return this.target ? this.target.tableId + ':' + this.target.rowId : null
		},
		items() {
			return this.settings.part === 'metadata'
				? rowMetadata(this.row)
				: rowFields(this.row, this.getColumns(false, this.target.tableId) ?? [])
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
		gap: calc(2 * var(--default-grid-baseline));
		margin: 0;
	}

	&__item dt {
		color: var(--color-text-maxcontrast);
	}

	&__item dd {
		margin: 0;
		overflow-wrap: anywhere;
	}
}
</style>
