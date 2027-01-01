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
				<ol v-if="step.columns.length > 1"
					class="form-steps-editor__order"
					:aria-label="t('tables', 'Order of the fields of step {number}', { number: index + 1 })"
					:data-cy="'formStepOrder' + index"
					@dragover.prevent>
					<li v-for="(option, position) in selectedOptions(step)"
						:key="option.id"
						class="form-steps-editor__field"
						:class="{ 'form-steps-editor__field--dragged': dragging !== null && dragging.step === index && dragging.position === position }"
						:draggable="true"
						@dragstart="dragStart(index, position)"
						@dragenter.prevent="dragOver(index, position)"
						@dragend="dragging = null">
						<DragHorizontalVariant class="form-steps-editor__handle" :size="20" />
						<span class="form-steps-editor__label">{{ option.label }}</span>
						<NcButton variant="tertiary"
							:disabled="position === 0"
							:aria-label="t('tables', 'Move {field} up', { field: option.label })"
							@click="moveColumn(index, position, position - 1)">
							<template #icon>
								<ChevronUp :size="20" />
							</template>
						</NcButton>
						<NcButton variant="tertiary"
							:disabled="position === step.columns.length - 1"
							:aria-label="t('tables', 'Move {field} down', { field: option.label })"
							@click="moveColumn(index, position, position + 1)">
							<template #icon>
								<ChevronDown :size="20" />
							</template>
						</NcButton>
					</li>
				</ol>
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
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import DragHorizontalVariant from 'vue-material-design-icons/DragHorizontalVariant.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import { useDataStore } from '../../store/data.js'

let nextKey = 0

/**
 * Edits the steps of a form page: per step a title and the columns of the table it asks
 * for, in order, plus what happens after a submit. A column is asked for in one step only.
 */
export default {
	name: 'FormStepsEditor',
	components: {
		ChevronDown,
		ChevronUp,
		DeleteOutline,
		DragHorizontalVariant,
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
			// The field being dragged: its step and its position in that step
			dragging: null,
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
		// Moves a field of a step to another position in the same step
		moveColumn(index, from, to) {
			const columns = [...this.value.steps[index].columns]
			if (to < 0 || to >= columns.length || from === to) {
				return
			}
			const [column] = columns.splice(from, 1)
			columns.splice(to, 0, column)
			this.updateStep(index, { columns })
		},
		dragStart(index, position) {
			this.dragging = { step: index, position }
		},
		// A field is only dropped within its own step
		dragOver(index, position) {
			if (this.dragging === null || this.dragging.step !== index || this.dragging.position === position) {
				return
			}
			this.moveColumn(index, this.dragging.position, position)
			this.dragging = { step: index, position }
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

.form-steps-editor__order {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) / 2);
	padding: 0;
	margin: 0;
	list-style: none;
}

.form-steps-editor__field {
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	padding-inline-start: var(--default-grid-baseline);
	background-color: var(--color-background-hover);
	border-radius: var(--border-radius-element);

	&--dragged {
		opacity: .5;
	}
}

.form-steps-editor__handle {
	cursor: grab;
	color: var(--color-text-maxcontrast);
}

.form-steps-editor__label {
	flex: 1;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
</style>
