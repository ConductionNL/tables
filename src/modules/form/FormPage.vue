<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="form-page" data-cy="formPage">
		<div v-if="loading" class="icon-loading" />
		<NcEmptyContent v-else-if="(!tableId && !shareToken) || !page.form || steps.length === 0"
			:name="t('tables', 'This form has no fields')"
			:description="t('tables', 'Ask the person who builds this application to choose the fields of the form.')" />
		<div v-else-if="submitted" class="form-page__done" role="status" data-cy="formPageConfirmation">
			<p>{{ page.form.confirmation || t('tables', 'Thank you. Your answer was saved.') }}</p>
			<NcButton variant="secondary" @click="restart">
				{{ t('tables', 'Fill in again') }}
			</NcButton>
		</div>
		<NcNoteCard v-else-if="!canSubmit" type="info" data-cy="formPageNoCreate">
			{{ t('tables', 'You can read this application, but you may not add rows to the table of this form.') }}
		</NcNoteCard>
		<form v-else
			ref="form"
			class="form-page__form"
			novalidate
			@submit.prevent="next">
			<ol v-if="steps.length > 1" class="form-page__steps" :aria-label="t('tables', 'Steps')">
				<li v-for="(step, index) in steps"
					:key="index"
					:class="{ 'form-page__step--current': index === stepIndex, 'form-page__step--done': index < stepIndex }"
					:aria-current="index === stepIndex ? 'step' : undefined">
					<span class="form-page__step-number">{{ index + 1 }}</span>
					<span class="form-page__step-title">{{ step.title || t('tables', 'Step {number}', { number: index + 1 }) }}</span>
				</li>
			</ol>
			<h2 v-if="currentStep.title" class="form-page__step-heading">
				{{ currentStep.title }}
			</h2>
			<div v-for="column in currentColumns"
				:key="column.id"
				:ref="'field-' + column.id"
				class="form-page__field"
				:data-cy="column.title">
				<ColumnFormComponent v-model:value="row[column.id]" :column="column" />
				<NcNoteCard v-if="showErrors && fieldError(column)" type="error">
					{{ fieldError(column) }}
				</NcNoteCard>
			</div>
			<div class="form-page__actions">
				<NcButton v-if="stepIndex > 0" variant="secondary" data-cy="formPageBack" @click="back">
					{{ t('tables', 'Back') }}
				</NcButton>
				<NcButton v-if="!isLastStep" variant="primary" type="submit" data-cy="formPageNext">
					{{ t('tables', 'Next') }}
				</NcButton>
				<NcButton v-else
					variant="primary"
					type="submit"
					:disabled="sending"
					data-cy="formPageSubmit">
					<template #icon>
						<Check :size="20" />
					</template>
					{{ t('tables', 'Submit') }}
				</NcButton>
			</div>
		</form>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcNoteCard } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { mapActions, mapState } from 'pinia'
import Check from 'vue-material-design-icons/Check.vue'
import ColumnFormComponent from '../main/partials/ColumnFormComponent.vue'
import rowHelper from '../../shared/components/ncTable/mixins/rowHelper.js'
import { useDataStore } from '../../store/data.js'
import permissionsMixin from '../../shared/components/ncTable/mixins/permissionsMixin.js'
import { useTablesStore } from '../../store/store.js'
import { NODE_TYPE_TABLE, PERMISSION_CREATE } from '../../shared/constants.ts'

export default {
	name: 'FormPage',
	components: {
		Check,
		ColumnFormComponent,
		NcButton,
		NcEmptyContent,
		NcNoteCard,
	},
	mixins: [rowHelper, permissionsMixin],
	props: {
		context: {
			type: Object,
			required: true,
		},
		page: {
			type: Object,
			required: true,
		},
		// The token of a form shared by link: the form then submits through the public route
		shareToken: {
			type: String,
			default: null,
		},
		// The form's columns as the public form page receives them, instead of loading the table's
		presetColumns: {
			type: Array,
			default: null,
		},
		// Values by column id that every new row gets; their columns are not shown as fields
		prefill: {
			type: Object,
			default: () => ({}),
		},
	},
	emits: ['open-row'],
	data() {
		return {
			loading: true,
			columns: [],
			row: {},
			stepIndex: 0,
			showErrors: false,
			sending: false,
			submitted: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['getTable']),
		// A form shared by link is checked by the server alone; in an application the node
		// grants create, or the reader may create rows in the table itself
		canSubmit() {
			if (this.shareToken || !this.tableId) {
				return true
			}
			const node = this.context.nodes?.[this.page.nodeRelId]
			if (node && (parseInt(node.permissions) & PERMISSION_CREATE) !== 0) {
				return true
			}
			const table = this.getTable(this.tableId)
			return !!table && this.canCreateRowInElement(table)
		},
		// The table the form creates rows in, through the node it is bound to
		tableId() {
			const node = this.context.nodes?.[this.page.nodeRelId]
			return node && parseInt(node.node_type) === NODE_TYPE_TABLE ? parseInt(node.node_id) : null
		},
		// The steps, each with the columns of the table it still finds
		steps() {
			const byId = new Map(this.columns.map(column => [column.id, column]))
			return (this.page.form?.steps ?? [])
				.map(step => ({ title: step.title, columns: step.columns.filter(id => !(String(id) in this.prefill)).map(id => byId.get(id)).filter(Boolean) }))
				.filter(step => step.columns.length > 0)
		},
		currentStep() {
			return this.steps[this.stepIndex] ?? { title: null, columns: [] }
		},
		currentColumns() {
			return this.currentStep.columns
		},
		isLastStep() {
			return this.stepIndex >= this.steps.length - 1
		},
	},
	async mounted() {
		if (this.presetColumns) {
			this.columns = this.presetColumns
		} else if (this.tableId) {
			this.columns = await this.getColumnsFromBE({ tableId: this.tableId })
		}
		this.loading = false
	},
	methods: {
		t,
		...mapActions(useDataStore, ['getColumnsFromBE']),
		/**
		 * @param {object} column a column of the current step
		 * @return {string} the problem with its value, or an empty string
		 */
		fieldError(column) {
			if (this.isMandatory(column) && !this.isValueValidForColumn(this.row[column.id], column)) {
				return t('tables', '"{columnTitle}" should not be empty', { columnTitle: column.title })
			}
			if (column.type === 'text-link' && this.row[column.id] && !this.isValidUrlProtocol(this.row[column.id])) {
				return t('tables', 'This link uses a protocol that is not allowed')
			}
			return ''
		},
		// Checks the fields of the current step and moves focus to the first one with a problem
		currentStepIsValid() {
			const invalid = this.currentColumns.find(column => this.fieldError(column) !== '')
			if (!invalid) {
				this.showErrors = false
				return true
			}
			this.showErrors = true
			this.$nextTick(() => {
				const field = this.$refs['field-' + invalid.id]
				const element = Array.isArray(field) ? field[0] : field
				element?.querySelector('input, textarea, [contenteditable="true"], button')?.focus()
			})
			return false
		},
		async next() {
			if (!this.currentStepIsValid()) {
				return
			}
			if (!this.isLastStep) {
				this.stepIndex++
				this.focusFirstField()
				return
			}
			await this.submit()
		},
		back() {
			this.showErrors = false
			this.stepIndex--
			this.focusFirstField()
		},
		focusFirstField() {
			this.$nextTick(() => this.$refs.form?.querySelector('.form-page__field input, .form-page__field textarea')?.focus())
		},
		async submit() {
			this.sending = true
			let created
			try {
				if (this.shareToken) {
					await axios.post(generateOcsUrl('/apps/tables/api/2/public/{token}/form', { token: this.shareToken }), { data: this.row })
					this.submitted = true
					return
				}
				const response = await axios.post(generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows', { tableId: this.tableId }), { data: { ...this.row, ...this.prefill } })
				created = response.data.ocs.data
			} catch (e) {
				showError(e.response?.data?.ocs?.data?.message ?? t('tables', 'The form could not be submitted'))
				return
			} finally {
				this.sending = false
			}
			if (this.page.form.afterSubmit === 'open') {
				this.$emit('open-row', { tableId: this.tableId, rowId: created.id })
				return
			}
			this.submitted = true
		},
		restart() {
			this.row = {}
			this.stepIndex = 0
			this.submitted = false
			this.focusFirstField()
		},
	},
}
</script>

<style scoped lang="scss">
.form-page {
	max-width: 720px;
	margin-inline: auto;
	padding: calc(2 * var(--default-grid-baseline));
	box-sizing: border-box;
}

.form-page__steps {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	list-style: none;
	padding: 0;
	margin-block-end: calc(4 * var(--default-grid-baseline));

	li {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
	}
}

.form-page__step-number {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 28px;
	height: 28px;
	border-radius: 50%;
	border: 2px solid currentColor;
	flex-shrink: 0;
}

.form-page__step--current {
	color: var(--color-main-text) !important;
	font-weight: bold;

	.form-page__step-number {
		background-color: var(--color-primary-element);
		border-color: var(--color-primary-element);
		color: var(--color-primary-element-text);
	}
}

.form-page__step--done .form-page__step-number {
	border-color: var(--color-primary-element);
	color: var(--color-primary-element);
}

.form-page__field {
	margin-block-end: calc(3 * var(--default-grid-baseline));
	min-width: 0;
}

.form-page__actions {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: calc(2 * var(--default-grid-baseline));
}

.form-page__done {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
