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
		<NcNoteCard v-else-if="cannotCreate" type="info" data-cy="formPageNoPermission">
			{{ t('tables', 'You can read this application, but you cannot add rows to it, so this form cannot be sent. Ask its owner for permission to add rows.') }}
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
import { mapActions } from 'pinia'
import Check from 'vue-material-design-icons/Check.vue'
import ColumnFormComponent from '../main/partials/ColumnFormComponent.vue'
import rowHelper from '../../shared/components/ncTable/mixins/rowHelper.js'
import { useDataStore } from '../../store/data.js'
import { useTablesStore } from '../../store/store.js'
import permissionsMixin from '../../shared/components/ncTable/mixins/permissionsMixin.js'
import { NODE_TYPE_TABLE } from '../../shared/constants.ts'
import { missingColumnDefaults } from '../../shared/utils/columnDefaults.js'

/**
 * @param {number|string|null|undefined} value the value of a number field
 * @return {boolean} whether it is empty or a finite number
 */
function isNumberOrEmpty(value) {
	if (value === null || value === undefined || value === '') {
		return true
	}
	return typeof value === 'number' ? Number.isFinite(value) : (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value)))
}

export default {
	name: 'FormPage',
	components: {
		Check,
		ColumnFormComponent,
		NcButton,
		NcEmptyContent,
		NcNoteCard,
	},
	mixins: [permissionsMixin, rowHelper],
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
	},
	emits: ['open-row'],
	data() {
		return {
			// False when the user may read the table but not add rows to it
			canCreate: true,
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
		// The table the form creates rows in, through the node it is bound to
		tableId() {
			const node = this.context.nodes?.[this.page.nodeRelId]
			return node && parseInt(node.node_type) === NODE_TYPE_TABLE ? parseInt(node.node_id) : null
		},
		// The steps, each with the columns of the table it still finds
		steps() {
			const byId = new Map(this.columns.map(column => [column.id, column]))
			return (this.page.form?.steps ?? [])
				.map(step => ({ title: step.title, columns: step.columns.map(id => byId.get(id)).filter(Boolean) }))
				.filter(step => step.columns.length > 0)
		},
		currentStep() {
			return this.steps[this.stepIndex] ?? { title: null, columns: [] }
		},
		currentColumns() {
			return this.currentStep.columns
		},
		// A form shared by link creates rows through its share, whoever fills it in
		cannotCreate() {
			return !this.shareToken && !this.canCreate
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
			this.canCreate = await this.mayCreateRows()
		}
		this.loading = false
	},
	methods: {
		t,
		...mapActions(useDataStore, ['getColumnsFromBE']),
		...mapActions(useTablesStore, ['loadContextTable']),
		/**
		 * @return {Promise<boolean>} whether the user may add rows to the table; true when that cannot be read, so the server decides
		 */
		async mayCreateRows() {
			try {
				await this.loadContextTable({ id: this.tableId })
			} catch (e) {
				return true
			}
			const table = useTablesStore().tables.find(candidate => candidate.id === this.tableId)
			return table ? this.canCreateRowInElement(table) : true
		},
		/**
		 * @param {object} column a column of the current step
		 * @return {string} the problem with its value, or an empty string
		 */
		fieldError(column) {
			if (this.isMandatory(column) && !this.isValueValidForColumn(this.row[column.id], column)) {
				return t('tables', '"{columnTitle}" should not be empty', { columnTitle: column.title })
			}
			if (column.type === 'number' && !isNumberOrEmpty(this.row[column.id])) {
				return t('tables', '"{columnTitle}" needs a number', { columnTitle: column.title })
			}
			if (column.type === 'text-link' && this.row[column.id] && !this.isValidUrlProtocol(this.row[column.id])) {
				return t('tables', 'This link uses a protocol that is not allowed')
			}
			return this.rangeError(column, this.row[column.id])
		},
		/**
		 * @param {object} column a column of the current step
		 * @param {number|string|null} value its value
		 * @return {string} why a number lies outside the range of its column, or an empty string
		 */
		rangeError(column, value) {
			if (!String(column.type).startsWith('number') || value === null || value === undefined || value === '') {
				return ''
			}
			const number = Number(value)
			if (Number.isNaN(number)) {
				return t('tables', '"{columnTitle}" should be a number', { columnTitle: column.title })
			}
			const min = column.numberMin ?? null
			const max = column.numberMax ?? null
			if (min !== null && number < min) {
				return t('tables', '"{columnTitle}" should be at least {min}', { columnTitle: column.title, min })
			}
			if (max !== null && number > max) {
				return t('tables', '"{columnTitle}" should be at most {max}', { columnTitle: column.title, max })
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
				// Columns the form does not ask for get their defaults, as in the row dialog
				const data = { ...missingColumnDefaults(this.columns, this.row), ...this.row }
				const response = await axios.post(generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows', { tableId: this.tableId }), { data })
				created = response.data.ocs.data
			} catch (e) {
				showError(e.response?.status === 429
					? t('tables', 'Too many submissions in a short time. Please try again later.')
					: (e.response?.data?.ocs?.data?.message ?? t('tables', 'The form could not be submitted')))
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
