<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="editingWidget ? t('tables', 'Configure widget') : t('tables', 'Add widget')"
		size="normal"
		data-cy="addWidgetModal"
		@closing="$emit('close')">
		<div v-if="!ready" class="modal__content">
			<NcLoadingIcon :size="32" :name="t('tables', 'Loading widget types')" class="add-widget__loading" data-cy="addWidgetLoading" />
		</div>
		<div v-else class="modal__content" @keydown.esc="onEscape">
			<div class="row space-T">
				<NcSelect :model-value="selectedType"
					class="add-widget__input"
					:input-label="t('tables', 'Widget type')"
					:options="typeOptions"
					:clearable="false"
					:disabled="editingWidget !== null"
					label="label"
					data-cy="addWidgetType"
					@update:model-value="selectType">
					<template #option="{ label }">
						<SelectOptionLabel :label="label" />
					</template>
					<template #selected-option="{ label }">
						<SelectOptionLabel :label="label" />
					</template>
				</NcSelect>
			</div>

			<div class="row space-T">
				<NcTextField v-model="title"
					class="add-widget__input"
					:label="t('tables', 'Title')"
					:maxlength="titleMaxLength"
					:helper-text="titleHint"
					data-cy="addWidgetTitle" />
			</div>

			<div class="row space-T">
				<IconField v-model="icon" :label="t('tables', 'Icon')" />
			</div>

			<div class="row space-T">
				<NcTextArea v-model="description"
					class="add-widget__input"
					:label="t('tables', 'Description')"
					:maxlength="descriptionMaxLength"
					resize="vertical"
					rows="2"
					data-cy="addWidgetDescription" />
			</div>

			<div class="row space-T add-widget__style">
				<NcSelect v-for="part in styleParts"
					:key="part.name"
					:model-value="colorOption(style[part.name])"
					class="add-widget__style-color"
					:input-label="part.label"
					:options="colorOptions"
					:placeholder="t('tables', 'None')"
					label="label"
					:data-cy="'addWidgetStyle-' + part.name"
					@update:model-value="option => style[part.name] = option?.id ?? null" />
			</div>

			<div v-if="hasSource" class="row space-T">
				<NcSelect :model-value="nodeOption"
					class="add-widget__input add-widget__input--required"
					:input-label="t('tables', 'Table or view')"
					:options="nodeOptions"
					:clearable="false"
					:required="true"
					:placeholder="t('tables', 'Pick a table or view of this application')"
					label="label"
					data-cy="addWidgetNode"
					@update:model-value="option => nodeRelId = option?.id ?? null">
					<template #option="{ label }">
						<SelectOptionLabel :label="label" />
					</template>
					<template #selected-option="{ label }">
						<SelectOptionLabel :label="label" />
					</template>
				</NcSelect>
				<p v-if="nodeOptions.length === 0" class="add-widget__hint">
					{{ t('tables', 'Add a table or view to the application first.') }}
				</p>
			</div>

			<SchemaForm v-if="widgetType"
				v-model="form.settings"
				:properties="widgetType.settings"
				:columns="sourceColumns"
				:source="widgetSource" />

			<div class="row space-T">
				<GroupsField v-model="groups"
					:limited-to-none="Array.isArray(editingWidget?.groups) && editingWidget.groups.length === 0"
					data-cy="addWidgetGroups" />
			</div>

			<p v-if="missingFields.length > 0" class="add-widget__hint" data-cy="addWidgetMissing">
				{{ t('tables', 'Still needed: {fields}', { fields: missingFields.join(', ') }, undefined, { escape: false, sanitize: false }) }}
			</p>
		</div>
		<template #actions>
			<NcButton variant="primary" :disabled="!ready || !canSubmit" data-cy="addWidgetSubmit" @click="submit">
				<template #icon>
					<Check :size="20" />
				</template>
				{{ editingWidget ? t('tables', 'Save widget') : t('tables', 'Add widget') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcDialog, NcLoadingIcon, NcSelect, NcTextArea, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions, mapState } from 'pinia'
import Check from 'vue-material-design-icons/Check.vue'
import SchemaForm from '../grid/SchemaForm.vue'
import GroupsField from '../../shared/components/ncGroupsField/GroupsField.vue'
import IconField from '../../shared/components/ncIconPicker/IconField.vue'
import SelectOptionLabel from '../../shared/components/SelectOptionLabel.vue'
import { useTablesStore } from '../../store/store.js'
import { useDataStore } from '../../store/data.js'
import { DESCRIPTION_MAX_LENGTH, TITLE_MAX_LENGTH, WIDGET_THEME_COLORS, applicationNodeOptions, findWidgetType, missingSettings, nodeTarget, trimText, widgetStyle, widgetTarget } from '../grid/gridLayout.js'
import { useWidgetForm } from '../../shared/adapter/useWidgetForm.js'
import { WIDGET_TYPE_CONTAINER, WIDGET_TYPE_ROW, WIDGET_TYPE_TABS, getWidgetComponent } from '../grid/widgetRegistry.js'

/**
 * Collects the type, title, icon, description and settings of a widget; the settings form comes from the
 * schema of the type. A widget of a type with a source also gets one of the
 * application's own tables or views. The parent places the widget on the grid.
 */
export default {
	name: 'AddWidget',
	components: {
		GroupsField,
		IconField,
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcSelect,
		NcTextArea,
		NcTextField,
		Check,
		SchemaForm,
		SelectOptionLabel,
	},
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		editingWidget: {
			type: Object,
			default: null,
		},
		// The nodes of the application by relation id: the only tables and views a widget can show
		nodes: {
			type: Object,
			default: () => ({}),
		},
		// The application the widget belongs to, for the column listings of its sources
		contextId: {
			type: Number,
			default: null,
		},
		// False for a widget in a tab: tabs go one level deep
		allowTabs: {
			type: Boolean,
			default: true,
		},
		// True on a detail page, the only page that has an open row to show
		allowRow: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['close', 'submit'],
	data() {
		return {
			selectedType: null,
			title: '',
			icon: null,
			description: '',
			// The type's settings; the type itself stays in selectedType for the select
			form: useWidgetForm(() => this.widgetTypes),
			nodeRelId: null,
			groups: [],
			// The columns of the picked source, for settings that name a column
			sourceColumns: [],
			style: { background: null, border: null },
			// False until the form is filled, so nothing typed early gets overwritten
			ready: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['widgetTypes', 'tables', 'views']),
		// A type the server knows but this frontend cannot show yet is not offered
		typeOptions() {
			return this.widgetTypes
				.filter(widgetType => getWidgetComponent(widgetType.type) !== null)
				.filter(widgetType => this.allowTabs || (widgetType.type !== WIDGET_TYPE_TABS && widgetType.type !== WIDGET_TYPE_CONTAINER))
				.filter(widgetType => this.allowRow || widgetType.type !== WIDGET_TYPE_ROW)
				.map(widgetType => ({ id: widgetType.type, label: widgetType.title }))
		},
		widgetType() {
			return findWidgetType(this.widgetTypes, this.selectedType?.id)
		},
		titleMaxLength() {
			return TITLE_MAX_LENGTH
		},
		descriptionMaxLength() {
			return DESCRIPTION_MAX_LENGTH
		},
		// What an empty title does differs: a table or view widget takes the title of its source
		titleHint() {
			return this.hasSource
				? t('tables', 'Shown above the widget, with the icon. Leave empty to use the title of the table or view.')
				: t('tables', 'Shown above the widget, with the icon. Leave empty to show no title and no icon.')
		},
		hasSource() {
			return !!this.widgetType?.hasSource
		},
		styleParts() {
			return [
				{ name: 'background', label: t('tables', 'Background') },
				{ name: 'border', label: t('tables', 'Border') },
			]
		},
		colorOptions() {
			const labels = {
				primary: t('tables', 'Primary'),
				success: t('tables', 'Success'),
				warning: t('tables', 'Warning'),
				error: t('tables', 'Error'),
				'background-dark': t('tables', 'Dark background'),
			}
			return WIDGET_THEME_COLORS.map(color => ({ id: color, label: labels[color] }))
		},
		nodeOptions() {
			return applicationNodeOptions(this.nodes, this.tables, this.views)
		},
		// The table or view picked for the widget, {type, id}, or null
		widgetSource() {
			return this.hasSource ? widgetTarget({ nodeRelId: this.nodeRelId }, this.nodes) : null
		},
		nodeOption() {
			return this.nodeOptions.find(option => option.id === this.nodeRelId) ?? null
		},
		// Only a type with a column setting needs the columns of its source
		needsColumns() {
			return this.hasSource && Object.values(this.widgetType?.settings ?? {}).some(setting => setting.type === 'column')
		},
		sourceTarget() {
			const node = Object.values(this.nodes ?? {}).find(node => parseInt(node.id) === this.nodeRelId)
			return node ? nodeTarget(node) : null
		},
		sourceColumnsKey() {
			return this.needsColumns && this.sourceTarget ? this.sourceTarget.type + ':' + this.sourceTarget.id : null
		},
		// The labels of the required fields that are still empty, by the same rule as the server
		missingFields() {
			if (!this.widgetType) {
				return []
			}
			const missing = this.hasSource && !this.nodeOption ? [t('tables', 'Table or view')] : []
			return [...missing, ...missingSettings(this.widgetType.settings, this.form.settings)]
		},
		canSubmit() {
			return !!this.widgetType && this.missingFields.length === 0
		},
	},
	watch: {
		async sourceColumnsKey(key) {
			this.sourceColumns = []
			if (key === null) {
				return
			}
			const { type, id } = this.sourceTarget
			const columns = await this.getColumnsFromBE(type === 'view' ? { tableId: null, viewId: id } : { tableId: id, viewId: null })
			if (key === this.sourceColumnsKey) {
				this.sourceColumns = columns ?? []
			}
		},
		showModal(open) {
			if (open) {
				this.ready = false
				this.reset()
			}
		},
	},
	methods: {
		/**
		 * Escape discards the draft, also from a text field, where the dialog itself leaves the key
		 * to the field. A list that is open closes first.
		 *
		 * @param {KeyboardEvent} event the key press
		 */
		onEscape(event) {
			if (event.defaultPrevented || event.target?.closest?.('[aria-expanded="true"]')) {
				return
			}
			this.$emit('close')
		},
		nodeTarget,
		...mapActions(useTablesStore, ['loadWidgetTypes']),
		...mapActions(useDataStore, ['getColumnsFromBE']),
		/**
		 * Fills the form for a new widget, or with the widget being configured. A widget being
		 * configured keeps its type also when this frontend has no renderer for it yet; a widget of
		 * a type the server does not know keeps no type here, so it can never be saved as another one.
		 */
		async reset() {
			// Awaited only when the types are missing, so the common case fills the form before it renders
			if (this.widgetTypes.length === 0) {
				await this.loadWidgetTypes()
			}
			if (this.editingWidget) {
				const editingType = findWidgetType(this.widgetTypes, this.editingWidget.type)
				this.selectedType = editingType ? { id: editingType.type, label: editingType.title } : null
				this.title = this.editingWidget.title ?? ''
				this.icon = this.editingWidget.icon ?? null
				this.description = this.editingWidget.description ?? ''
				this.form.prefill(this.editingWidget)
				this.nodeRelId = this.editingWidget.nodeRelId ?? null
				this.groups = [...(this.editingWidget.groups ?? [])]
				this.style = { background: null, border: null, ...widgetStyle(this.editingWidget.style) }
			} else {
				this.groups = []
				this.title = ''
				this.icon = null
				this.description = ''
				this.style = { background: null, border: null }
				this.selectType(this.typeOptions[0] ?? null)
			}
			this.ready = true
		},
		/**
		 * A type the user picks starts from the defaults of that type. Only this resets the form,
		 * so loading a widget to configure keeps its settings.
		 *
		 * @param {object|null} option the picked type
		 */
		selectType(option) {
			this.selectedType = option
			this.form.setType(option?.id ?? null)
			this.nodeRelId = null
		},
		/**
		 * @param {string|null} color a theme colour name
		 * @return {object|null} its option in the colour pickers
		 */
		colorOption(color) {
			return this.colorOptions.find(option => option.id === color) ?? null
		},
		/**
		 * The groups of the widget, unchanged (everyone, or none left) when the field was not changed.
		 *
		 * @return {string[]|null} group ids, or null for everyone
		 */
		submittedGroups() {
			const before = this.editingWidget?.groups ?? null
			return JSON.stringify([...this.groups].sort()) === JSON.stringify([...(before ?? [])].sort()) ? before : [...this.groups]
		},
		/**
		 * Hands the widget to the parent, which places it on the grid.
		 */
		submit() {
			if (!this.canSubmit) {
				return
			}
			this.$emit('submit', {
				type: this.widgetType.type,
				title: trimText(this.title),
				icon: this.icon,
				description: trimText(this.description),
				settings: this.form.toWidget().settings,
				nodeRelId: this.hasSource ? this.nodeRelId : null,
				groups: this.submittedGroups(),
				style: widgetStyle(this.style),
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.modal__content {
	padding-inline-end: 0 !important;

	.add-widget__input {
		width: 100%;
	}

	.add-widget__style {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
	}

	.add-widget__style-color {
		flex: 1 1 12rem;
	}

	.add-widget__hint {
		color: var(--color-text-maxcontrast);
	}

	.add-widget__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}
}

// The mark has an empty alternative text, so it stays out of the accessible name
.add-widget__input--required :deep(.input-field__label)::after {
	content: ' *' / '';
}
</style>
