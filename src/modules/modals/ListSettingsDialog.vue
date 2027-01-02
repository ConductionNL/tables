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
			<div v-for="(rule, index) in sortRules"
				:key="index"
				class="list-settings__sort-rule"
				:data-cy="'listSettingsSortRule' + index">
				<div class="list-settings__sort-column">
					<NcSelect v-model="rule.column"
						:input-label="index === 0 ? t('tables', 'Sort by') : t('tables', 'Then by')"
						:options="sortOptions(index)"
						:placeholder="index === 0 ? t('tables', 'As the table or view sorts') : t('tables', 'Pick a column')"
						label="label"
						:data-cy="index === 0 ? 'listSettingsSort' : 'listSettingsSort' + index" />
					<NcButton v-if="index > 0"
						variant="tertiary"
						:aria-label="t('tables', 'Remove this sort rule')"
						:data-cy="'listSettingsSortRemove' + index"
						@click="removeSortRule(index)">
						<template #icon>
							<Close :size="20" />
						</template>
					</NcButton>
				</div>
				<NcRadioGroup v-if="rule.column"
					v-model="rule.mode"
					:label="t('tables', 'Order')"
					:data-cy="index === 0 ? 'listSettingsSortMode' : 'listSettingsSortMode' + index">
					<NcRadioGroupButton :label="t('tables', 'Ascending')" value="ASC" />
					<NcRadioGroupButton :label="t('tables', 'Descending')" value="DESC" />
				</NcRadioGroup>
			</div>
			<NcButton v-if="canAddSortRule"
				variant="tertiary"
				data-cy="listSettingsSortAdd"
				@click="addSortRule">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('tables', 'Add a sort rule') }}
			</NcButton>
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
import Close from 'vue-material-design-icons/Close.vue'
import Plus from 'vue-material-design-icons/Plus.vue'

// The most sort rules a list page keeps, as the API accepts them
const MAX_SORT_RULES = 3

/**
 * Asks which columns a list page shows, how it sorts, which columns it offers as quick
 * filters and whether a row opens its detail page. Emits the settings, or null to return
 * the page to the list of its table or view.
 */
export default {
	name: 'ListSettingsDialog',
	components: {
		Close,
		NcButton,
		NcCheckboxRadioSwitch,
		NcDialog,
		NcRadioGroup,
		NcRadioGroupButton,
		NcSelect,
		Plus,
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
			// The sort rules as [{column, mode}], with the column as a select option; always one row
			sortRules: [{ column: null, mode: 'ASC' }],
			quickFilters: [],
			opensDetail: true,
		}
	},
	computed: {
		columnOptions() {
			return this.columns.map(column => ({ id: column.id, label: column.title || '#' + column.id }))
		},
		// Another rule can follow once every rule names a column and a column is left over
		canAddSortRule() {
			return this.sortRules.length < Math.min(MAX_SORT_RULES, this.columnOptions.length)
				&& this.sortRules.every(rule => rule.column !== null)
		},
	},
	watch: {
		showModal(open) {
			if (open) {
				const settings = this.listSettings
				const optionsOf = ids => (ids ?? []).map(id => this.columnOptions.find(option => option.id === id)).filter(Boolean)
				this.shown = optionsOf(settings?.columns)
				const rules = (settings?.sort ?? [])
					.map(rule => ({ column: optionsOf([rule.columnId])[0] ?? null, mode: rule.mode ?? 'ASC' }))
					.filter(rule => rule.column !== null)
					.slice(0, MAX_SORT_RULES)
				this.sortRules = rules.length > 0 ? rules : [{ column: null, mode: 'ASC' }]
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
				sort: this.sortRules
					.filter(rule => rule.column !== null)
					.map(rule => ({ columnId: rule.column.id, mode: rule.mode })),
				quickFilters: this.quickFilters.map(option => option.id),
				opensDetail: this.opensDetail,
			})
		},
		// Columns a rule may sort by: those no other rule uses
		sortOptions(index) {
			const taken = this.sortRules.filter((rule, i) => i !== index && rule.column !== null).map(rule => rule.column.id)
			return this.columnOptions.filter(option => !taken.includes(option.id))
		},
		addSortRule() {
			if (this.canAddSortRule) {
				this.sortRules.push({ column: null, mode: 'ASC' })
			}
		},
		removeSortRule(index) {
			this.sortRules.splice(index, 1)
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

	&__sort-rule {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
	}

	&__sort-column {
		display: flex;
		align-items: flex-end;
		gap: var(--default-grid-baseline);

		> :first-child {
			flex: 1 1 auto;
		}
	}
}
</style>
