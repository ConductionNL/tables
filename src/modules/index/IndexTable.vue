<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-table" data-cy="indexTable">
		<div class="index-table__scroll">
			<table class="index-table__table">
				<thead>
					<tr>
						<th v-for="column in columns" :key="column.key" scope="col">
							{{ column.title }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(row, index) in rows" :key="row['@self'] ? row['@self'].id : index">
						<td v-for="column in columns"
							:key="column.key"
							:class="'index-table__cell--' + column.kind">
							<span v-if="isHidden(row, column)" class="index-table__hidden" data-cy="indexTableNotAccessible">
								{{ t('tables', 'Not accessible') }}
							</span>
							<template v-else>
								{{ text(row, column) }}
							</template>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</template>

<script>
import { cellKind, cellText, columnKey, NOT_ACCESSIBLE } from './indexCells.js'

/**
 * The rows of one listing page as a table: every cell drawn by the type and format of its
 * column, and a relation cell showing the title of the row it points at.
 */
export default {
	name: 'IndexTable',
	props: {
		columnDefinitions: {
			type: Array,
			required: true,
		},
		rows: {
			type: Array,
			required: true,
		},
	},
	computed: {
		columns() {
			return this.columnDefinitions.map(column => ({
				key: columnKey(column),
				title: column.title,
				kind: cellKind(column),
				definition: column,
			}))
		},
	},
	methods: {
		text(row, column) {
			return cellText(column.definition, row[column.key])
		},
		isHidden(row, column) {
			return this.text(row, column) === NOT_ACCESSIBLE
		},
	},
}
</script>

<style lang="scss" scoped>
.index-table {
	min-width: 0;

	&__scroll {
		overflow-x: auto;
	}

	&__table {
		width: 100%;
		border-collapse: collapse;

		th, td {
			padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
			text-align: start;
			border-bottom: 1px solid var(--color-border);
		}
	}

	&__cell--number {
		text-align: end;
		font-variant-numeric: tabular-nums;
	}

	&__hidden {
		color: var(--color-text-maxcontrast);
	}
}
</style>
