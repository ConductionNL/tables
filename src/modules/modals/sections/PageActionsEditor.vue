<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="page-actions-editor" data-cy="pageActionsEditor">
		<legend class="page-actions-editor__legend">
			{{ t('tables', 'Actions') }}
		</legend>
		<div v-for="(action, index) in modelValue"
			:key="action.id"
			class="page-actions-editor__row"
			:data-cy="'pageActionRow-' + index">
			<NcTextField :model-value="action.label"
				class="page-actions-editor__label"
				:label="t('tables', 'Label')"
				:maxlength="100"
				@update:model-value="label => change(index, { label })" />
			<IconField :model-value="action.icon"
				:label="t('tables', 'Icon')"
				:data-cy="'pageActionIcon-' + index"
				@update:model-value="icon => change(index, { icon: icon || null })" />
			<NcSelect :model-value="kindOption(action.kind)"
				class="page-actions-editor__kind"
				:input-label="t('tables', 'Does')"
				:options="kindOptions"
				:clearable="false"
				label="label"
				:data-cy="'pageActionKind-' + index"
				@update:model-value="option => changeKind(index, option.kind)" />
			<NcSelect v-if="action.kind === 'set_value' || action.kind === 'create_row'"
				:model-value="nodeOption(action.settings?.nodeRelId)"
				class="page-actions-editor__page"
				:input-label="action.kind === 'set_value' ? t('tables', 'In table or view') : t('tables', 'Adds a row to')"
				:options="nodeOptions"
				:clearable="false"
				label="label"
				:data-cy="'pageActionNode-' + index"
				@update:model-value="option => changeNode(index, option.nodeRelId)" />
			<template v-if="action.kind === 'set_value'">
				<NcSelect :model-value="columnOption(action.settings?.nodeRelId, action.settings?.columnId)"
					class="page-actions-editor__page"
					:input-label="t('tables', 'Column')"
					:options="columnOptions(action.settings?.nodeRelId)"
					:clearable="false"
					label="label"
					:data-cy="'pageActionColumn-' + index"
					@update:model-value="option => changeSettings(index, { columnId: option.columnId, value: null })" />
				<NcTextField :model-value="valueText(action.settings?.value)"
					class="page-actions-editor__label"
					:label="t('tables', 'Sets the value')"
					:type="columnType(action.settings?.nodeRelId, action.settings?.columnId) === 'number' ? 'number' : 'text'"
					:data-cy="'pageActionValue-' + index"
					@update:model-value="text => changeSettings(index, { value: parseValue(action.settings?.nodeRelId, action.settings?.columnId, text) })" />
			</template>
			<div v-if="action.kind === 'create_row'" class="page-actions-editor__values">
				<div v-for="(cell, valueIndex) in action.settings?.values ?? []"
					:key="valueIndex"
					class="page-actions-editor__row"
					:data-cy="'pageActionValueRow-' + index + '-' + valueIndex">
					<NcSelect :model-value="columnOption(action.settings?.nodeRelId, cell.columnId)"
						class="page-actions-editor__page"
						:input-label="t('tables', 'Column')"
						:options="columnOptions(action.settings?.nodeRelId)"
						:clearable="false"
						label="label"
						@update:model-value="option => changeValue(index, valueIndex, { columnId: option.columnId, value: null })" />
					<NcTextField :model-value="valueText(cell.value)"
						class="page-actions-editor__label"
						:label="t('tables', 'Value')"
						:type="columnType(action.settings?.nodeRelId, cell.columnId) === 'number' ? 'number' : 'text'"
						@update:model-value="text => changeValue(index, valueIndex, { value: parseValue(action.settings?.nodeRelId, cell.columnId, text) })" />
					<NcButton variant="tertiary"
						:aria-label="t('tables', 'Remove this value')"
						@click="removeValue(index, valueIndex)">
						<template #icon>
							<TrashCanOutline :size="20" />
						</template>
					</NcButton>
				</div>
				<NcButton variant="tertiary"
					:disabled="unusedColumnOptions(action).length === 0"
					:data-cy="'pageActionAddValue-' + index"
					@click="addValue(index)">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('tables', 'Fill a column') }}
				</NcButton>
			</div>
			<NcSelect v-if="action.kind === 'open_page'"
				:model-value="pageOption(action.settings?.page)"
				class="page-actions-editor__page"
				:input-label="t('tables', 'Opens page')"
				:options="pageOptions"
				:clearable="false"
				label="label"
				@update:model-value="option => changeSettings(index, { page: option?.slug })" />
			<NcSelect v-else-if="action.kind === 'create_row'"
				:model-value="pageOption(action.settings?.page)"
				class="page-actions-editor__page"
				:input-label="t('tables', 'Opens the new row on')"
				:options="pageOptions"
				label="label"
				@update:model-value="option => changeSettings(index, { page: option?.slug ?? null })" />
			<NcButton variant="tertiary"
				:aria-label="t('tables', 'Remove action {label}', { label: action.label || index + 1 })"
				@click="remove(index)">
				<template #icon>
					<TrashCanOutline :size="20" />
				</template>
			</NcButton>
		</div>
		<NcButton variant="secondary" :disabled="modelValue.length >= 20 || pageOptions.length === 0" data-cy="pageActionAdd" @click="add">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('tables', 'Add action') }}
		</NcButton>
	</fieldset>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcSelect, NcTextField } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import { mapActions, mapState } from 'pinia'
import { contextPages, pageTitle } from '../../grid/gridLayout.js'
import IconField from '../../../shared/components/ncIconPicker/IconField.vue'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import { NODE_TYPE_TABLE } from '../../../shared/constants.ts'

/**
 * Edits the actions of a page: each a label, a kind and the settings of that kind (a page
 * to open, or a table or view of the application with the column and value it writes).
 * The value is the list the actions route takes.
 */
export default {
	name: 'PageActionsEditor',
	components: {
		IconField,
		NcButton,
		NcSelect,
		NcTextField,
		Plus,
		TrashCanOutline,
	},
	props: {
		modelValue: {
			type: Array,
			default: () => [],
		},
		context: {
			type: Object,
			default: null,
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			// columns per node relation id, loaded when an action names the node
			columnsByNodeRel: {},
		}
	},
	computed: {
		...mapState(useTablesStore, ['getTable', 'getView']),
		kindOptions() {
			return [
				{ kind: 'open_page', label: t('tables', 'Open a page') },
				{ kind: 'set_value', label: t('tables', 'Set a value') },
				{ kind: 'create_row', label: t('tables', 'Add a row') },
			]
		},
		nodeOptions() {
			return Object.values(this.context?.nodes ?? {}).map(node => {
				const element = node.node_type === NODE_TYPE_TABLE ? this.getTable(node.node_id) : this.getView(node.node_id)
				return { nodeRelId: node.id, label: element?.title ?? t('tables', 'Table or view {id}', { id: node.node_id }) }
			})
		},
		pageOptions() {
			return contextPages(this.context).map(page => ({ slug: page.slug, label: pageTitle(page) }))
		},
	},
	watch: {
		modelValue: {
			handler(actions) {
				actions.forEach(action => this.loadColumns(action.settings?.nodeRelId))
			},
			immediate: true,
		},
	},
	methods: {
		t,
		...mapActions(useDataStore, ['getColumnsFromBE']),
		kindOption(kind) {
			return this.kindOptions.find(option => option.kind === kind) ?? null
		},
		nodeOption(nodeRelId) {
			return this.nodeOptions.find(option => option.nodeRelId === nodeRelId) ?? null
		},
		columnOptions(nodeRelId) {
			return (this.columnsByNodeRel[nodeRelId] ?? []).map(column => ({ columnId: column.id, label: column.title, type: column.type }))
		},
		columnOption(nodeRelId, columnId) {
			return this.columnOptions(nodeRelId).find(option => option.columnId === columnId) ?? null
		},
		columnType(nodeRelId, columnId) {
			return this.columnOption(nodeRelId, columnId)?.type ?? null
		},
		valueText(value) {
			return value === null || value === undefined ? '' : String(value)
		},
		// A number column stores a number, every other column the text as typed; empty clears the cell
		parseValue(nodeRelId, columnId, text) {
			if (text === '') {
				return null
			}
			return this.columnType(nodeRelId, columnId) === 'number' && !Number.isNaN(Number(text)) ? Number(text) : text
		},
		async loadColumns(nodeRelId) {
			const node = this.context?.nodes?.[nodeRelId]
			if (!node || this.columnsByNodeRel[nodeRelId]) {
				return
			}
			this.columnsByNodeRel[nodeRelId] = []
			const columns = node.node_type === NODE_TYPE_TABLE
				? await this.getColumnsFromBE({ tableId: node.node_id })
				: await this.getColumnsFromBE({ viewId: node.node_id })
			this.columnsByNodeRel[nodeRelId] = columns ?? []
		},
		changeKind(index, kind) {
			const firstNode = this.nodeOptions[0]?.nodeRelId
			const settings = {
				open_page: { page: this.pageOptions[0]?.slug },
				set_value: { nodeRelId: firstNode, columnId: null, value: null },
				create_row: { nodeRelId: firstNode, values: [], page: null },
			}[kind]
			this.change(index, { kind, settings })
		},
		unusedColumnOptions(action) {
			const used = new Set((action.settings?.values ?? []).map(cell => cell.columnId))
			return this.columnOptions(action.settings?.nodeRelId).filter(option => !used.has(option.columnId))
		},
		changeValue(index, valueIndex, fields) {
			const values = this.modelValue[index].settings.values.map((cell, i) => i === valueIndex ? { ...cell, ...fields } : cell)
			this.changeSettings(index, { values })
		},
		removeValue(index, valueIndex) {
			this.changeSettings(index, { values: this.modelValue[index].settings.values.filter((_, i) => i !== valueIndex) })
		},
		addValue(index) {
			const column = this.unusedColumnOptions(this.modelValue[index])[0]
			if (column) {
				this.changeSettings(index, { values: [...(this.modelValue[index].settings.values ?? []), { columnId: column.columnId, value: null }] })
			}
		},
		changeNode(index, nodeRelId) {
			const action = this.modelValue[index]
			this.changeSettings(index, action.kind === 'set_value' ? { nodeRelId, columnId: null, value: null } : { nodeRelId, values: [] })
		},
		pageOption(slug) {
			return this.pageOptions.find(option => option.slug === slug) ?? null
		},
		change(index, fields) {
			this.$emit('update:modelValue', this.modelValue.map((action, i) => i === index ? { ...action, ...fields } : action))
		},
		changeSettings(index, fields) {
			this.change(index, { settings: { ...this.modelValue[index].settings, ...fields } })
		},
		remove(index) {
			this.$emit('update:modelValue', this.modelValue.filter((_, i) => i !== index))
		},
		add() {
			const taken = new Set(this.modelValue.map(action => action.id))
			let n = this.modelValue.length + 1
			while (taken.has('action-' + n)) {
				n++
			}
			this.$emit('update:modelValue', [...this.modelValue, { id: 'action-' + n, label: '', icon: null, kind: 'open_page', settings: { page: this.pageOptions[0]?.slug } }])
		},
	},
}
</script>

<style lang="scss" scoped>
.page-actions-editor {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));

	&__legend {
		font-weight: bold;
		margin-bottom: var(--default-grid-baseline);
	}

	&__row {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__values {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		flex: 1 1 100%;
	}

	&__label,
	&__kind,
	&__page {
		flex: 1 1 200px;
		min-width: 0;
	}
}
</style>
