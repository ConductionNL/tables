<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="t('tables', 'Configure the list')"
		size="normal"
		is-form
		data-cy="listSettingsDialog"
		@closing="$emit('close')"
		@submit="submit">
		<div class="list-settings">
			<NcSelect v-model="shown"
				:input-label="t('tables', 'Columns')"
				:options="columnOptions"
				:multiple="true"
				:placeholder="t('tables', 'All columns of the table or view')"
				label="label"
				data-cy="listSettingsColumns" />
			<NcSelect v-model="sortColumn"
				:input-label="t('tables', 'Sort by')"
				:options="columnOptions"
				:placeholder="t('tables', 'As the table or view sorts')"
				label="label"
				data-cy="listSettingsSort" />
			<NcRadioGroup v-if="sortColumn"
				v-model="sortMode"
				:label="t('tables', 'Order')"
				data-cy="listSettingsSortMode">
				<NcRadioGroupButton :label="t('tables', 'Ascending')" value="ASC" />
				<NcRadioGroupButton :label="t('tables', 'Descending')" value="DESC" />
			</NcRadioGroup>
			<NcSelect v-model="quickFilters"
				:input-label="t('tables', 'Quick filters')"
				:options="columnOptions"
				:multiple="true"
				:placeholder="t('tables', 'No quick filters')"
				label="label"
				data-cy="listSettingsQuickFilters" />
			<NcCheckboxRadioSwitch v-model="opensDetail" type="switch" data-cy="listSettingsOpensDetail">
				{{ t('tables', 'A row opens its detail page') }}
			</NcCheckboxRadioSwitch>
		</div>
		<template #actions>
			<NcButton data-cy="listSettingsReset" @click="reset">
				{{ t('tables', 'Use the list of the table or view') }}
			</NcButton>
			<NcButton variant="primary"
				type="submit"
				:disabled="pending"
				data-cy="listSettingsSubmit">
				{{ t('tables', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcCheckboxRadioSwitch, NcDialog, NcRadioGroup, NcRadioGroupButton, NcSelect } from '@nextcloud/vue'

/**
 * Asks which columns a list page shows, how it sorts, which columns it offers as quick
 * filters and whether a row opens its detail page. Emits the settings, or null to return
 * the page to the list of its table or view.
 */
export default {
	name: 'ListSettingsDialog',
	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcRadioGroup,
		NcRadioGroupButton,
		NcSelect,
	},
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		// The current list settings of the page, or null for the list of its table or view
		listSettings: {
			type: Object,
			default: null,
		},
		// The columns the page's table or view shows, as {id, title}
		columns: {
			type: Array,
			default: () => [],
		},
		// The settings are being saved
		pending: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['close', 'submit'],
	data() {
		return {
			shown: [],
			sortColumn: null,
			sortMode: 'ASC',
			quickFilters: [],
			opensDetail: true,
		}
	},
	computed: {
		columnOptions() {
			return this.columns.map(column => ({ id: column.id, label: column.title || '#' + column.id }))
		},
	},
	watch: {
		showModal(open) {
			if (open) {
				const settings = this.listSettings
				const optionsOf = ids => (ids ?? []).map(id => this.columnOptions.find(option => option.id === id)).filter(Boolean)
				this.shown = optionsOf(settings?.columns)
				const sort = settings?.sort?.[0] ?? null
				this.sortColumn = sort ? (optionsOf([sort.columnId])[0] ?? null) : null
				this.sortMode = sort?.mode ?? 'ASC'
				this.quickFilters = optionsOf(settings?.quickFilters)
				this.opensDetail = settings?.opensDetail ?? true
			}
		},
	},
	methods: {
		submit() {
			if (this.pending) {
				return
			}
			this.$emit('submit', {
				columns: this.shown.map(option => option.id),
				sort: this.sortColumn ? [{ columnId: this.sortColumn.id, mode: this.sortMode }] : [],
				quickFilters: this.quickFilters.map(option => option.id),
				opensDetail: this.opensDetail,
			})
		},
		reset() {
			if (!this.pending) {
				this.$emit('submit', null)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.list-settings {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
