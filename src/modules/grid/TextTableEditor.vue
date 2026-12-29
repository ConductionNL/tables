<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="text-table-editor" data-cy="textTableEditor">
		<legend class="text-table-editor__legend">
			{{ label }}<span v-if="required" aria-hidden="true"> *</span>
		</legend>
		<div v-if="headers.length > 0" class="text-table-editor__scroll">
			<table class="text-table-editor__table">
				<thead>
					<tr>
						<th v-for="(header, column) in headers" :key="column" scope="col">
							<div class="text-table-editor__cell">
								<NcTextField :model-value="header"
									:label="t('tables', 'Title of column {number}', { number: column + 1 })"
									:maxlength="titleMaxLength"
									:required="true"
									data-cy="textTableEditorHeader"
									@update:model-value="title => setHeader(column, title)" />
								<NcButton variant="tertiary"
									:aria-label="t('tables', 'Remove column {number}', { number: column + 1 })"
									data-cy="textTableEditorRemoveColumn"
									@click="removeColumn(column)">
									<template #icon>
										<TrashCanOutline :size="20" />
									</template>
								</NcButton>
							</div>
						</th>
						<td />
					</tr>
				</thead>
				<tbody>
					<tr v-for="(row, rowIndex) in rows" :key="rowIndex" data-cy="textTableEditorRow">
						<td v-for="(cell, column) in row" :key="column">
							<NcTextField :model-value="cell"
								:label="t('tables', 'Row {row}, column {column}', { row: rowIndex + 1, column: column + 1 })"
								:maxlength="cellMaxLength"
								data-cy="textTableEditorCell"
								@update:model-value="text => setCell(rowIndex, column, text)" />
						</td>
						<td>
							<NcButton variant="tertiary"
								:aria-label="t('tables', 'Remove row {number}', { number: rowIndex + 1 })"
								data-cy="textTableEditorRemoveRow"
								@click="removeRow(rowIndex)">
								<template #icon>
									<TrashCanOutline :size="20" />
								</template>
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<div class="text-table-editor__actions">
			<NcButton :disabled="headers.length >= maxColumns" data-cy="textTableEditorAddColumn" @click="addColumn">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('tables', 'Add column') }}
			</NcButton>
			<NcButton :disabled="headers.length === 0 || rows.length >= maxRows" data-cy="textTableEditorAddRow" @click="addRow">
				<template #icon>
					<Plus :size="20" />
				</template>
				{{ t('tables', 'Add row') }}
			</NcButton>
		</div>
		<p class="text-table-editor__hint">
			{{ t('tables', 'At most {columns} columns and {rows} rows.', { columns: maxColumns, rows: maxRows }) }}
		</p>
	</fieldset>
</template>

<script>
import { NcButton, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import Plus from 'vue-material-design-icons/Plus.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import { TITLE_MAX_LENGTH } from './gridLayout.js'

/**
 * Edits a small table of text in a widget's settings: a title per column and rows of one
 * text per column, in the shape the server stores (`{headers, rows}`).
 */
export default {
	name: 'TextTableEditor',
	components: {
		NcButton,
		NcTextField,
		Plus,
		TrashCanOutline,
	},
	props: {
		modelValue: {
			type: Object,
			default: null,
		},
		label: {
			type: String,
			required: true,
		},
		required: {
			type: Boolean,
			default: false,
		},
		// As the TEXT_TABLE_* limits of GridWidgetTypes on the server
		maxColumns: {
			type: Number,
			default: 10,
		},
		maxRows: {
			type: Number,
			default: 50,
		},
		cellMaxLength: {
			type: Number,
			default: 500,
		},
	},
	emits: ['update:modelValue'],
	computed: {
		headers() {
			return this.modelValue?.headers ?? []
		},
		rows() {
			return this.modelValue?.rows ?? []
		},
		titleMaxLength() {
			return TITLE_MAX_LENGTH
		},
	},
	methods: {
		t,
		/**
		 * @param {string[]} headers the column titles
		 * @param {string[][]} rows the rows
		 */
		emit(headers, rows) {
			this.$emit('update:modelValue', { headers, rows })
		},
		setHeader(column, title) {
			this.emit(this.headers.map((header, index) => index === column ? title : header), this.rows)
		},
		setCell(rowIndex, column, text) {
			this.emit(this.headers, this.rows.map((row, index) => index === rowIndex ? row.map((cell, cellIndex) => cellIndex === column ? text : cell) : row))
		},
		addColumn() {
			this.emit([...this.headers, ''], this.rows.map(row => [...row, '']))
		},
		removeColumn(column) {
			const headers = this.headers.filter((header, index) => index !== column)
			// A table without columns holds no rows, as the server requires
			this.emit(headers, headers.length === 0 ? [] : this.rows.map(row => row.filter((cell, index) => index !== column)))
		},
		addRow() {
			this.emit(this.headers, [...this.rows, this.headers.map(() => '')])
		},
		removeRow(rowIndex) {
			this.emit(this.headers, this.rows.filter((row, index) => index !== rowIndex))
		},
	},
}
</script>

<style lang="scss" scoped>
.text-table-editor {
	min-width: 0;
	margin-block-start: calc(2 * var(--default-grid-baseline));

	&__legend {
		font-weight: bold;
	}

	// The table scrolls inside the form on a narrow screen, never the page
	&__scroll {
		max-width: 100%;
		overflow-x: auto;
	}

	&__table {
		border-collapse: collapse;

		th,
		td {
			min-width: 10rem;
			padding: var(--default-grid-baseline);
			vertical-align: top;
		}

		td:last-child {
			min-width: 0;
		}
	}

	&__cell {
		display: flex;
		align-items: flex-end;
		gap: var(--default-grid-baseline);
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
		margin-block-start: calc(2 * var(--default-grid-baseline));
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}
}
</style>
