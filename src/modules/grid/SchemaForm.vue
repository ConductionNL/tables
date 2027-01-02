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
			<NcSelect v-if="isFieldName(name, property) && source"
				class="schema-form__input"
				:model-value="fieldNameOption(name, value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="fieldNameOptions(name)"
				:loading="fieldsLoading"
				label="label"
				@update:model-value="option => set(name, option?.value ?? '')" />
			<NcTextField v-else-if="property.type === 'string' || property.type === 'url' || property.type === 'icon'"
				class="schema-form__input"
				:type="property.type === 'url' ? 'url' : 'text'"
				:model-value="value(name)"
				:label="property.title"
				:required="!!property.required"
				:helper-text="property.hint"
				@update:model-value="text => set(name, text)" />
			<NcSelect v-else-if="property.type === 'dashboardwidget'"
				class="schema-form__input"
				:model-value="dashboardWidgetOption(value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="dashboardWidgets"
				:loading="dashboardWidgetsLoading"
				label="label"
				@update:model-value="option => set(name, option?.value ?? '')" />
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
			<NcSelect v-else-if="property.type === 'column'"
				class="schema-form__input"
				:model-value="columnOption(property, value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="columnOptions(property)"
				:placeholder="t('tables', 'Pick a column of the table or view')"
				label="label"
				@update:model-value="option => set(name, option?.id ?? null)" />
			<NcSelect v-else-if="property.type === 'field'"
				class="schema-form__input"
				:model-value="fieldOption(value(name))"
				:input-label="property.title"
				:required="!!property.required"
				:options="fieldOptions"
				:loading="fieldsLoading"
				:disabled="!source"
				:placeholder="source ? '' : t('tables', 'Pick a table or view first')"
				label="label"
				@update:model-value="option => set(name, option?.value ?? '')" />
			<TabsEditor v-else-if="property.type === 'tabs'"
				:model-value="value(name) ?? []"
				:label="property.title"
				:required="!!property.required"
				:max-items="property.maxItems"
				@update:model-value="tabs => set(name, tabs)" />
			<FileField v-else-if="property.type === 'file'"
				:model-value="value(name) ?? ''"
				:label="property.title + (property.required ? ' *' : '')"
				:mime-types="property.mimeTypes ?? []"
				@update:model-value="fileId => set(name, fileId)" />
			<NcTextField v-else-if="property.type === 'number'"
				class="schema-form__input"
				type="number"
				:model-value="value(name) === null || value(name) === undefined ? '' : String(value(name))"
				:label="property.title"
				:required="!!property.required"
				:helper-text="property.hint"
				@update:model-value="text => set(name, text === '' ? null : Number(text))" />
			<ListEditor v-else-if="property.type === 'filter'"
				:model-value="value(name) ?? []"
				:label="property.title"
				:add-label="t('tables', 'Add filter')"
				:fields="filterFields"
				:max-items="property.maxItems"
				@update:model-value="filters => set(name, filters)" />
			<ListEditor v-else-if="property.type === 'stats'"
				:model-value="value(name) ?? []"
				:label="property.title"
				:add-label="t('tables', 'Add number')"
				:fields="statFields"
				:max-items="property.maxItems"
				@update:model-value="stats => set(name, stats)" />
			<LinkEditor v-else-if="property.type === 'link'"
				:model-value="value(name)"
				:label="property.title"
				:required="!!property.required"
				@update:model-value="link => set(name, link)" />
			<LinkItemsEditor v-else-if="property.type === 'links'"
				:model-value="value(name) ?? []"
				:label="property.title"
				:required="!!property.required"
				:max-items="property.maxItems"
				:with-icon="!!property.withIcon"
				@update:model-value="items => set(name, items)" />
			<WidgetFilterEditor v-else-if="property.type === 'filterGroups'"
				:target="source"
				:model-value="value(name) ?? []"
				:label="property.title"
				@update:model-value="filter => set(name, filter)" />
			<TextTableEditor v-else-if="property.type === 'table'"
				:model-value="value(name) ?? null"
				:label="property.title"
				:required="!!property.required"
				@update:model-value="table => set(name, table)" />
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { NcSelect, NcTextArea, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { listFields } from '../../shared/adapter/tablesSchema.js'
import SelectOptionLabel from '../../shared/components/SelectOptionLabel.vue'
import LinkEditor from './LinkEditor.vue'
import LinkItemsEditor from './LinkItemsEditor.vue'
import TabsEditor from './TabsEditor.vue'
import FileField from './FileField.vue'
import ListEditor from './ListEditor.vue'
import TextTableEditor from './TextTableEditor.vue'
import WidgetFilterEditor from './WidgetFilterEditor.vue'

// The text settings that hold one field of the widget's source, as the server checks them
const FIELD_NAME_SETTINGS = ['field', 'dateField', 'groupBy', 'stackBy', 'titleField', 'subtitleField', 'imageField', 'latitudeField', 'longitudeField', 'geojsonField']
// The settings among them that may also name when a row was created or last changed
const DATE_SETTINGS = ['dateField', 'groupBy', 'stackBy']

// The operators of the rows listing a widget filter can use
const FILTER_OPERATORS = ['is-equal', 'is-not-equal', 'contains', 'begins-with', 'ends-with', 'is-greater-than', 'is-greater-than-or-equal', 'is-lower-than', 'is-lower-than-or-equal', 'is-empty']

/**
 * Renders the settings form of a widget from the schema of its type, so a
 * new widget type needs a schema on the server and a renderer, not a dialog.
 */
export default {
	name: 'SchemaForm',
	components: {
		FileField,
		LinkEditor,
		LinkItemsEditor,
		NcSelect,
		NcTextArea,
		NcTextField,
		ListEditor,
		SelectOptionLabel,
		TabsEditor,
		TextTableEditor,
		WidgetFilterEditor,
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
		// The columns of the widget's source, for settings of type column
		columns: {
			type: Array,
			default: () => [],
		},
		// The table or view of the widget, {type, id}; a field setting lists its columns
		source: {
			type: Object,
			default: null,
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			fields: [],
			fieldsLoading: false,
			dashboardWidgets: [],
			dashboardWidgetsLoading: false,
		}
	},
	computed: {
		// Whether a setting picks from the columns of the source, which are then read
		hasFieldProperty() {
			return Object.entries(this.properties).some(([name, property]) => property.type === 'field' || property.type === 'filter' || property.type === 'stats' || this.isFieldName(name, property))
		},
		hasDashboardWidgetProperty() {
			return Object.values(this.properties).some(property => property.type === 'dashboardwidget')
		},
		// The columns of the source by the name a setting stores: the technical name, else the id
		columnNameOptions() {
			return this.fields.map(column => ({ value: column.technicalName || String(column.id), label: column.title }))
		},
		fieldOptions() {
			return this.fields.map(column => ({ value: String(column.id), label: column.title }))
		},
		filterFields() {
			return [
				{ key: 'field', label: t('tables', 'Column'), options: this.source ? this.columnNameOptions : undefined },
				{ key: 'operator', label: t('tables', 'Operator'), options: FILTER_OPERATORS.map(value => ({ value, label: value })) },
				{ key: 'value', label: t('tables', 'Value') },
			]
		},
		// the calculations come from the stat widget schema, so they stay one list
		statFields() {
			return [
				{ key: 'label', label: t('tables', 'Label') },
				{ key: 'aggregate', label: t('tables', 'Calculation'), options: this.calculations },
				{ key: 'field', label: t('tables', 'Column'), options: this.source ? [{ value: '', label: t('tables', 'None, to count rows') }, ...this.columnNameOptions] : undefined },
			]
		},
		calculations() {
			return this.properties.stats?.options ?? [{ value: 'count', label: t('tables', 'Number of rows') }]
		},
	},
	watch: {
		source: {
			handler: 'loadFields',
			immediate: true,
		},
		hasFieldProperty: 'loadFields',
		hasDashboardWidgetProperty: {
			handler: 'loadDashboardWidgets',
			immediate: true,
		},
	},
	methods: {
		t,
		/**
		 * Reads the Dashboard widgets a page can show, for a setting that names one
		 */
		async loadDashboardWidgets() {
			if (!this.hasDashboardWidgetProperty) {
				return
			}
			this.dashboardWidgetsLoading = true
			try {
				const response = await axios.get(generateOcsUrl('/apps/tables/api/2/dashboard-widgets'))
				this.dashboardWidgets = response.data.ocs.data.map(widget => ({ value: widget.id, label: widget.title }))
			} catch (error) {
				console.error('Could not load the Dashboard widgets', error)
				this.dashboardWidgets = []
			} finally {
				this.dashboardWidgetsLoading = false
			}
		},
		/**
		 * The option for a stored widget id; an id that is no longer offered still shows by its id
		 *
		 * @param {string} id the stored Dashboard widget id
		 * @return {object|null} the select option
		 */
		dashboardWidgetOption(id) {
			if (!id) {
				return null
			}
			return this.dashboardWidgets.find(option => option.value === id) ?? { value: id, label: id }
		},
		/**
		 * Reads the columns of the source for the field settings, without reading a row
		 */
		async loadFields() {
			const source = this.source
			if (!source || !this.hasFieldProperty) {
				this.fields = []
				return
			}
			this.fieldsLoading = true
			try {
				const fields = await listFields(source)
				if (this.source === source) {
					this.fields = fields
				}
			} catch (error) {
				console.error('Could not load the fields of the source', error)
				this.fields = []
			} finally {
				this.fieldsLoading = false
			}
		},
		/**
		 * @param {string} name property name
		 * @param {object} property the property
		 * @return {boolean} whether the text setting holds one field of the source
		 */
		isFieldName(name, property) {
			return property.type === 'string' && FIELD_NAME_SETTINGS.includes(name)
		},
		/**
		 * @param {string} name property name
		 * @return {Array<{value: string, label: string}>} the columns of the source, and for a date the row's own dates
		 */
		fieldNameOptions(name) {
			const dates = DATE_SETTINGS.includes(name)
				? [{ value: 'createdAt', label: t('tables', 'Created at') }, { value: 'updatedAt', label: t('tables', 'Last edited at') }]
				: []
			return [...this.columnNameOptions, ...dates]
		},
		/**
		 * @param {string} name property name
		 * @param {string} value the stored technical name, column id or meta field
		 * @return {object|null} its option; a value the source does not have keeps showing as it is
		 */
		fieldNameOption(name, value) {
			if (!value) {
				return null
			}
			const column = this.fields.find(candidate => String(candidate.id) === String(value))
			const stored = column ? (column.technicalName || String(column.id)) : value
			return this.fieldNameOptions(name).find(option => option.value === stored) ?? { value, label: value }
		},
		/**
		 * @param {object} property the column property
		 * @return {Array} the columns of the source of the type the property accepts
		 */
		columnOptions(property) {
			return this.columns
				.filter(column => !property.columnType || (column.type === property.columnType && !column.subtype))
				.map(column => ({ id: column.id, label: column.title }))
		},
		/**
		 * @param {object} property the column property
		 * @param {number|null} value the stored column id
		 * @return {object|null} the option of the column, null when the source has no such column
		 */
		columnOption(property, value) {
			return this.columnOptions(property).find(option => option.id === value) ?? null

		},
		/**
		 * @param {string} value the stored column id
		 * @return {object|null} the option of the column, null when empty or not a column of the source
		 */
		fieldOption(value) {
			return this.fieldOptions.find(option => option.value === value) ?? null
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

	&__file-actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
		margin-top: var(--default-grid-baseline);
	}
}

// The mark has an empty alternative text, so it stays out of the accessible name
.schema-form__field--required > .schema-form__input :deep(:is(.input-field__label, .textarea__label))::after {
	content: ' *' / '';
}
</style>
