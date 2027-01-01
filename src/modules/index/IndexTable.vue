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
						<th v-if="hasActions" scope="col" class="index-table__actions-head">
							<span class="hidden-visually">{{ t('tables', 'Actions') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(row, index) in rows"
						:key="row['@self'] ? row['@self'].id : index"
						:tabindex="hasActions ? 0 : undefined"
						data-cy="indexTableRow"
						@contextmenu.prevent="openMenu(index)"
						@keydown="onKeydown($event, index)">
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
						<td v-if="hasActions" class="index-table__actions">
							<NcActions v-if="actionsOf(row).length > 0"
								:open="openIndex === index"
								:aria-label="t('tables', 'Actions of this row')"
								@update:open="setOpen(index, $event)">
								<NcActionLink v-for="action in actionsOf(row)"
									:key="action.id"
									:href="hrefOf(action)"
									@click="onNavigate($event, action)">
									{{ action.label }}
								</NcActionLink>
							</NcActions>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</template>

<script>
import { NcActionLink, NcActions } from '@nextcloud/vue'
import { cellKind, cellText, columnKey, NOT_ACCESSIBLE } from './indexCells.js'
import { opensRowMenu } from './indexRowActions.js'

/**
 * The rows of one listing page as a table: every cell drawn by the type and format of its
 * column, and a relation cell showing the title of the row it points at.
 */
export default {
	name: 'IndexTable',
	components: { NcActionLink, NcActions },
	props: {
		// Builds the actions of a row; without it the table has no action menu.
		rowActions: {
			type: Function,
			default: null,
		},
		columnDefinitions: {
			type: Array,
			required: true,
		},
		rows: {
			type: Array,
			required: true,
		},
	},
	data() {
		return { openIndex: null }
	},
	computed: {
		hasActions() {
			return this.rowActions !== null
		},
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
		actionsOf(row) {
			return this.rowActions ? this.rowActions(row) : []
		},
		hrefOf(action) {
			return this.$router.resolve(action.to).href
		},
		onNavigate(event, action) {
			event.preventDefault()
			this.openIndex = null
			this.$router.push(action.to)
		},
		openMenu(index) {
			if (this.hasActions) {
				this.openIndex = index
			}
		},
		setOpen(index, open) {
			this.openIndex = open ? index : null
		},
		onKeydown(event, index) {
			if (this.hasActions && event.target === event.currentTarget && opensRowMenu(event)) {
				event.preventDefault()
				this.openIndex = index
			}
		},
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

	&__actions {
		width: 1%;
		white-space: nowrap;
	}

	&__hidden {
		color: var(--color-text-maxcontrast);
	}
}
</style>
