<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="schema-form">
		<div v-for="(property, name) in properties"
			:key="name"
			class="schema-form__field"
			:class="{ 'schema-form__field--required': property.required }"
			:data-cy="fieldDataCy(name)">
			<NcTextField v-if="property.type === 'string'"
				class="schema-form__input"
				:model-value="value(name)"
				:label="property.title"
				:required="!!property.required"
				:helper-text="property.hint"
				@update:model-value="text => set(name, text)" />
			<NcTextArea v-else-if="property.type === 'text'"
				class="schema-form__input"
				:model-value="value(name)"
				:label="property.title"
				:required="!!property.required"
				:helper-text="property.hint"
				resize="vertical"
				rows="6"
				@update:model-value="text => set(name, text)" />
			<NcSelect v-else-if="property.type === 'enum'"
				class="schema-form__input"
				:model-value="enumOption(property, value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="property.options"
				:clearable="false"
				label="label"
				@update:model-value="option => set(name, option?.value ?? property.default)">
				<template #option="{ label }">
					<SelectOptionLabel :label="label" />
				</template>
				<template #selected-option="{ label }">
					<SelectOptionLabel :label="label" />
				</template>
			</NcSelect>
			<NcSelect v-else-if="property.type === 'page'"
				class="schema-form__input"
				:model-value="pageOption(property, value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="pageOptions(property)"
				:placeholder="pageOptions(property).length === 0 ? t('tables', 'This application has no page of this kind yet') : undefined"
				label="label"
				@update:model-value="option => set(name, option?.value ?? '')" />
			<NcSelect v-else-if="property.type === 'column'"
				class="schema-form__input"
				:model-value="columnOption(property, value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="columnOptions(property)"
				:placeholder="columnOptions(property).length === 0 ? t('tables', 'Choose a page whose table has a column of this kind first') : undefined"
				label="label"
				@update:model-value="option => set(name, option?.value ?? '')" />
			<p v-if="property.type === 'column' && property.hint" class="schema-form__hint">
				{{ property.hint }}
			</p>
			<TabsEditor v-else-if="property.type === 'tabs'"
				:model-value="value(name) ?? []"
				:label="property.title"
				:required="!!property.required"
				:max-items="property.maxItems"
				@update:model-value="tabs => set(name, tabs)" />
		</div>
	</div>
</template>

<script>
import { NcSelect, NcTextArea, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { mapState } from 'pinia'
import { useTablesStore } from '../../store/store.js'
import SelectOptionLabel from '../../shared/components/SelectOptionLabel.vue'
import TabsEditor from './TabsEditor.vue'

/**
 * Renders the settings form of a widget from the schema of its type, so a
 * new widget type needs a schema on the server and a renderer, not a dialog.
 */
export default {
	name: 'SchemaForm',
	components: {
		NcSelect,
		NcTextArea,
		NcTextField,
		SelectOptionLabel,
		TabsEditor,
	},
	props: {
		properties: {
			type: Object,
			required: true,
		},
		modelValue: {
			type: Object,
			required: true,
		},
		// The pages of the application, for settings that name a page
		pages: {
			type: Array,
			default: () => [],
		},
		// The table of the page the widget is on, for column settings without a page of their own
		ownTableId: {
			type: Number,
			default: null,
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			// columns by table id, loaded when a column setting needs them
			columnsByTable: {},
		}
	},
	computed: {
		...mapState(useTablesStore, ['activeContext']),
	},
	methods: {
		t,
		/**
		 * @param {object} property a column property
		 * @return {number|null} the id of the table behind the page the property names its column of
		 */
		columnTableId(property) {
			if (!property.ofPage) {
				return this.ownTableId
			}
			const pageId = this.modelValue[property.ofPage]
			const page = this.pages.find(candidate => String(candidate.id) === String(pageId))
			const node = page?.node_rel_id ? this.activeContext?.nodes?.[page.node_rel_id] : null
			return node && node.node_type === 0 ? node.node_id : null
		},
		/**
		 * @param {object} property a column property
		 * @return {Array<{value: string, label: string}>} the columns of the type it asks for
		 */
		columnOptions(property) {
			const tableId = this.columnTableId(property)
			if (tableId === null) {
				return []
			}
			if (!(tableId in this.columnsByTable)) {
				this.loadColumns(tableId)
				return []
			}
			return this.columnsByTable[tableId]
				.filter(column => !property.columnType || column.type === property.columnType)
				.map(column => ({ value: String(column.id), label: column.title }))
		},
		/**
		 * @param {object} property a column property
		 * @param {string} value the stored column id
		 * @return {object|null} the option of that column
		 */
		columnOption(property, value) {
			return this.columnOptions(property).find(option => option.value === value) ?? null
		},
		/**
		 * @param {number} tableId the table to load the columns of
		 */
		async loadColumns(tableId) {
			this.columnsByTable[tableId] = []
			try {
				const response = await axios.get(generateOcsUrl('/apps/tables/api/2/columns/table/{tableId}', { tableId }))
				this.columnsByTable[tableId] = response.data.ocs.data
			} catch (e) {
				this.columnsByTable[tableId] = []
			}
		},
		/**
		 * @param {object} property a page property
		 * @return {Array<{value: string, label: string}>} the pages of the type it asks for
		 */
		pageOptions(property) {
			return this.pages
				.filter(page => !property.pageType || page.page_type === property.pageType)
				.map(page => ({ value: String(page.id), label: page.title || t('tables', 'Page {id}', { id: page.id }) }))
		},
		/**
		 * @param {object} property a page property
		 * @param {string} value the stored page id
		 * @return {object|null} the option of that page
		 */
		pageOption(property, value) {
			return this.pageOptions(property).find(option => option.value === value) ?? null
		},
		/**
		 * @param {string} name property name
		 * @return {string} the data-cy of the field, in camelCase
		 */
		fieldDataCy(name) {
			return 'widgetField' + name.charAt(0).toUpperCase() + name.slice(1)
		},
		/**
		 * @param {string} name property name
		 * @return {string|Array|null} the current value of the property
		 */
		value(name) {
			return this.modelValue[name]
		},
		/**
		 * @param {string} name property name
		 * @param {string|Array|null} value the new value of the property
		 */
		set(name, value) {
			this.$emit('update:modelValue', { ...this.modelValue, [name]: value })
		},
		/**
		 * @param {object} property the enum property
		 * @param {string} value the stored value
		 * @return {object|null} the option of the value, else the option of the default
		 */
		enumOption(property, value) {
			return property.options.find(option => option.value === value) ?? property.options.find(option => option.value === property.default) ?? null
		},
	},
}
</script>

<style lang="scss" scoped>
.schema-form {
	&__field {
		margin-top: calc(2 * var(--default-grid-baseline));
	}

	&__input {
		width: 100%;
	}

	&__hint {
		color: var(--color-text-maxcontrast);
		margin-top: var(--default-grid-baseline);
	}
}

// The mark has an empty alternative text, so it stays out of the accessible name
.schema-form__field--required > .schema-form__input :deep(:is(.input-field__label, .textarea__label))::after {
	content: ' *' / '';
}
</style>
