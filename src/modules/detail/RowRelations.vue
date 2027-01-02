<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-relations" data-cy="rowRelations">
		<section v-for="group in sections"
			:key="group.key"
			class="row-relations__group"
			data-cy="rowRelationGroup">
			<h3 class="row-relations__heading">
				{{ group.heading }}
			</h3>
			<ul>
				<NcListItem v-for="row in group.rows"
					:key="row.tableId + ':' + row.rowId"
					:name="row.title"
					:to="row.to"
					:compact="true"
					data-cy="rowRelation" />
			</ul>
			<p v-if="group.total > group.rows.length" class="row-relations__more">
				{{ n('tables', 'And {count} more row', 'And {count} more rows', group.total - group.rows.length, { count: group.total - group.rows.length }) }}
			</p>
		</section>
	</div>
</template>

<script>
import { NcListItem } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { detailPageForTable } from '../grid/gridLayout.js'

/**
 * The rows the open row relates to and the rows that relate to it, one section per
 * relation column. A row opens on the detail page of its table in the same application,
 * or on its table when the application has none.
 */
export default {
	name: 'RowRelations',

	components: {
		NcListItem,
	},

	props: {
		relations: {
			type: Object,
			required: true,
		},
		context: {
			type: Object,
			default: null,
		},
	},

	computed: {
		sections() {
			const section = (direction, group) => ({
				key: direction + ':' + group.columnId,
				heading: direction === 'outgoing'
					? group.columnTitle
					: t('tables', '{column} in {table}', { column: group.columnTitle, table: group.tableTitle }),
				total: group.total,
				rows: group.rows.map(row => ({ ...row, to: this.rowRoute(row) })),
			})
			return [
				...(this.relations.outgoing ?? []).map(group => section('outgoing', group)),
				...(this.relations.incoming ?? []).map(group => section('incoming', group)),
			]
		},
	},

	methods: {
		t,
		n,
		rowRoute(row) {
			const page = this.context ? detailPageForTable(this.context, row.tableId) : null
			return page
				? { name: 'contextPageRow', params: { contextId: this.context.id, pageId: page.id, rowId: row.rowId } }
				: { name: 'tableRow', params: { tableId: row.tableId, rowId: row.rowId } }
		},
	},
}
</script>

<style lang="scss" scoped>
.row-relations {
	padding: 0 calc(2 * var(--default-grid-baseline));

	&__heading {
		font-size: var(--default-font-size);
		font-weight: bold;
		margin: calc(3 * var(--default-grid-baseline)) 0 var(--default-grid-baseline);
	}

	&__more {
		color: var(--color-text-maxcontrast);
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
	}
}
</style>
