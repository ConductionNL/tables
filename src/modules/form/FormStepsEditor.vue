<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="form-steps-editor" data-cy="formStepsEditor">
		<legend>{{ t('tables', 'Steps of the form') }}</legend>
		<div v-if="loading" class="icon-loading" />
		<template v-else>
			<div v-for="(step, index) in steps"
				:key="step.key"
				class="form-steps-editor__step"
				:data-cy="'formStep' + index">
				<NcTextField :model-value="step.title"
					:label="t('tables', 'Title of step {number}', { number: index + 1 })"
					:maxlength="200"
					@update:model-value="title => updateStep(index, { title })" />
				<NcSelect :model-value="selectedOptions(step)"
					:input-label="t('tables', 'Fields of step {number}', { number: index + 1 })"
					:options="availableOptions(index)"
					:multiple="true"
					:close-on-select="false"
					label="label"
					@update:model-value="options => updateStep(index, { columns: options.map(option => option.id) })" />
				<NcButton v-if="steps.length > 1"
					variant="tertiary"
					:aria-label="t('tables', 'Remove step {number}', { number: index + 1 })"
					@click="removeStep(index)">
					<template #icon>
						<DeleteOutline :size="20" />
					</template>
				</NcButton>
			</div>
			<NcNoteCard v-if="missingMandatory.length > 0" type="warning" data-cy="formMissingMandatory">
				{{ t('tables', 'Add the mandatory fields to a step, or no one can submit the form: {fields}', { fields: missingMandatory.join(', ') }) }}
			</NcNoteCard>
			<NcNoteCard v-if="notPublic.length > 0" type="info" data-cy="formNotPublic">
				{{ t('tables', 'A form with these fields cannot be shared by link with people without an account: {fields}', { fields: notPublic.join(', ') }) }}
			</NcNoteCard>
			<NcButton variant="secondary" data-cy="formStepAdd" @click="addStep">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('tables', 'Add step') }}
			</NcButton>
			<NcRadioGroup :model-value="value.afterSubmit"
				:label="t('tables', 'After a submit')"
				@update:model-value="afterSubmit => emitValue({ afterSubmit })">
				<NcRadioGroupButton :label="t('tables', 'Show a confirmation')" value="confirm" />
				<NcRadioGroupButton :label="t('tables', 'Open the new row')" value="open" />
			</NcRadioGroup>
			<NcTextArea v-if="value.afterSubmit === 'confirm'"
				:model-value="value.confirmation ?? ''"
				:label="t('tables', 'Confirmation text')"
				:maxlength="2000"
				rows="2"
				@update:model-value="confirmation => emitValue({ confirmation })" />
		</template>
	</fieldset>
</template>

<script>
import { NcButton, NcNoteCard, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextArea, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions } from 'pinia'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import { useDataStore } from '../../store/data.js'
import { ColumnTypes } from '../../shared/components/ncTable/mixins/columnHandler.js'

const NOT_PUBLIC_TYPES = [ColumnTypes.Relation, ColumnTypes.Usergroup, ColumnTypes.TextLink, ColumnTypes.File, ColumnTypes.TextContact, ColumnTypes.TextCalendar]

let nextKey = 0

/**
 * Edits the steps of a form page: per step a title and the columns of the table it asks
 * for, in order, plus what happens after a submit. A column is asked for in one step only.
 */
export default {
	name: 'FormStepsEditor',
	components: {
		DeleteOutline,
		NcButton,
		NcNoteCard,
		NcRadioGroup,
		NcRadioGroupButton,
		NcSelect,
		NcTextArea,
		NcTextField,
		Plus,
	},
	props: {
		// The table the form creates rows in
		tableId: {
			type: Number,
			required: true,
		},
		// The form as the API takes it: {steps: [{title, columns}], afterSubmit, confirmation}
		value: {
			type: Object,
			required: true,
		},
	},
	emits: ['update:value', 'update:missing-mandatory'],
	data() {
		return {
			loading: true,
			columns: [],
			keys: [],
		}
	},
	computed: {
		steps() {
			return this.value.steps.map((step, index) => ({ ...step, key: this.keys[index] ?? index }))
		},
		// Titles of the mandatory columns no step asks for: without them the row route refuses every submit
		missingMandatory() {
			const listed = new Set(this.value.steps.flatMap(step => step.columns))
			return this.columns.filter(column => column.id >= 0 && column.mandatory && !listed.has(column.id)).map(column => column.title)
		},
		// Titles of the chosen columns a visitor cannot fill: relations, links and users or groups point at data a visitor may not see,
		// files, contacts and calendar items come from the visitor's own account, which a visitor does not have
		notPublic() {
			const listed = new Set(this.value.steps.flatMap(step => step.columns))
			return this.columns
				.filter(column => listed.has(column.id))
				.filter(column => NOT_PUBLIC_TYPES.includes(column.type))
				.map(column => column.title)
		},
		options() {
			return this.columns.filter(column => column.id >= 0).map(column => ({ id: column.id, label: column.title }))
		},
	},
	watch: {
		missingMandatory: {
			immediate: true,
			handler(titles) {
				this.$emit('update:missing-mandatory', titles)
			},
		},
		tableId: {
			immediate: true,
			async handler(tableId) {
				this.loading = true
				this.columns = await this.getColumnsFromBE({ tableId })
				this.loading = false
			},
		},
	},
	created() {
		this.keys = this.value.steps.map(() => nextKey++)
	},
	methods: {
		t,
		...mapActions(useDataStore, ['getColumnsFromBE']),
		selectedOptions(step) {
			return step.columns.map(id => this.options.find(option => option.id === id)).filter(Boolean)
		},
		// The columns no other step asks for
		availableOptions(index) {
			const elsewhere = new Set(this.value.steps.filter((other, i) => i !== index).flatMap(other => other.columns))
			return this.options.filter(option => !elsewhere.has(option.id))
		},
		updateStep(index, change) {
			const steps = this.value.steps.map((step, i) => i === index ? { ...step, ...change } : step)
			this.emitValue({ steps })
		},
		addStep() {
			this.keys.push(nextKey++)
			this.emitValue({ steps: [...this.value.steps, { title: '', columns: [] }] })
		},
		removeStep(index) {
			this.keys.splice(index, 1)
			this.emitValue({ steps: this.value.steps.filter((step, i) => i !== index) })
		},
		emitValue(change) {
			this.$emit('update:value', { ...this.value, ...change })
		},
	},
}
</script>

<style lang="scss" scoped>
.form-steps-editor {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));

	legend {
		font-weight: bold;
		margin-block-end: var(--default-grid-baseline);
	}
}

.form-steps-editor__step {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	padding: calc(2 * var(--default-grid-baseline));
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}
</style>
