<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-activity" data-cy="rowActivity">
		<div v-if="loading && entries.length === 0" class="icon-loading" />
		<NcEmptyContent v-else-if="error" :name="t('tables', 'The activity could not be loaded')">
			<template #icon>
				<AlertCircleOutline :size="20" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="entries.length === 0" :name="t('tables', 'No activity yet')">
			<template #icon>
				<LightningBoltOutline :size="20" />
			</template>
		</NcEmptyContent>
		<ol v-else class="row-activity__list">
			<li v-for="entry in entries" :key="entry.id" class="row-activity__entry">
				<div class="row-activity__head">
					<NcUserBubble v-if="entry.userId" :user="entry.userId" :display-name="entry.userId" />
					<span v-else class="row-activity__system">{{ t('tables', 'System') }}</span>
					<span class="row-activity__action">{{ actionLabel(entry.action) }}</span>
					<NcDateTime class="row-activity__time" :timestamp="Date.parse(entry.createdAt)" />
				</div>
				<ul v-if="entry.changes.length > 0" class="row-activity__changes">
					<li v-for="change in entry.changes" :key="change.columnId">
						<span class="row-activity__column">{{ columnTitle(change.columnId) }}</span>
						<span class="row-activity__values">
							<del v-if="entry.action !== 'create'">{{ formatValue(change.old, change.columnId) }}</del>
							<span v-if="entry.action !== 'create'" aria-hidden="true">→</span>
							<ins v-if="entry.action !== 'delete'">{{ formatValue(change.new, change.columnId) }}</ins>
						</span>
					</li>
				</ul>
			</li>
		</ol>
		<NcButton v-if="hasMore"
			variant="tertiary"
			:disabled="loading"
			wide
			@click="loadMore">
			{{ t('tables', 'Show older activity') }}
		</NcButton>
	</div>
</template>

<script>
import { NcButton, NcDateTime, NcEmptyContent, NcUserBubble } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { mapActions, mapState } from 'pinia'
import { useDataStore } from '../../store/data.js'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import LightningBoltOutline from 'vue-material-design-icons/LightningBoltOutline.vue'

import { activityValueText } from './rowValues.js'

const PAGE_SIZE = 25

export default {
	name: 'RowActivity',

	components: {
		AlertCircleOutline,
		LightningBoltOutline,
		NcButton,
		NcDateTime,
		NcEmptyContent,
		NcUserBubble,
	},

	props: {
		tableId: {
			type: Number,
			required: true,
		},
		rowId: {
			type: Number,
			required: true,
		},
		columns: {
			type: Array,
			default: () => [],
		},
		// the row as api/2 returns it, for the names of the files it holds now
		row: {
			type: Object,
			default: null,
		},
	},

	data() {
		return {
			entries: [],
			page: 0,
			pages: 0,
			loading: false,
			error: false,
		}
	},

	computed: {
		...mapState(useDataStore, ['getRelations']),
		hasMore() {
			return this.page < this.pages
		},
	},

	watch: {
		rowId: {
			immediate: true,
			handler() {
				this.reload()
			},
		},
		tableId: {
			immediate: true,
			handler(tableId) {
				if (this.columns.some(column => column.type === 'relation')) {
					this.loadRelationsFromBE({ tableId })
				}
			},
		},
	},

	methods: {
		t,
		...mapActions(useDataStore, ['loadRelationsFromBE']),
		async reload() {
			this.entries = []
			this.page = 0
			this.pages = 0
			await this.loadMore()
		},
		async loadMore() {
			this.loading = true
			this.error = false
			try {
				const url = generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/audit', { tableId: this.tableId, rowId: this.rowId })
				const response = await axios.get(url, { params: { page: this.page + 1, limit: PAGE_SIZE } })
				const data = response.data.ocs.data
				this.entries.push(...data.results)
				this.page = data.page
				this.pages = data.pages
			} catch (e) {
				this.error = true
			} finally {
				this.loading = false
			}
		},
		actionLabel(action) {
			switch (action) {
			case 'create': return t('tables', 'created the row')
			case 'delete': return t('tables', 'deleted the row')
			default: return t('tables', 'changed the row')
			}
		},
		columnTitle(columnId) {
			return this.columns.find(column => column.id === columnId)?.title ?? t('tables', 'Column {id}', { id: columnId })
		},
		/**
		 * A stored value as the row shows it: the label of the row a relation points at, the label
		 * of an option, the name of a file, the title of a link, the display name of a user.
		 *
		 * @param {string|number|boolean|Array|object|null} value the value as the audit trail stored it
		 * @param {number} columnId its column
		 * @return {string} the text
		 */
		formatValue(value, columnId) {
			if (value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) {
				return t('tables', '(empty)')
			}
			const column = this.columns.find(candidate => candidate.id === columnId)
			if (column?.type === 'relation') {
				const label = this.getRelations(columnId)?.[value]?.label
				if (label) {
					return label
				}
			}
			const shown = column ? activityValueText(value, column, this.row) : ''
			if (shown) {
				return shown
			}
			return typeof value === 'object' ? JSON.stringify(value) : String(value)
		},
	},
}
</script>

<style lang="scss" scoped>
.row-activity__list,
.row-activity__changes {
	list-style: none;
	margin: 0;
	padding: 0;
}

.row-activity__entry {
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.row-activity__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 8px;
}

.row-activity__time,
.row-activity__system {
	color: var(--color-text-maxcontrast);
}

.row-activity__changes li {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 8px;
	padding-inline-start: 8px;
	overflow-wrap: anywhere;
}

.row-activity__column {
	font-weight: bold;
}

del {
	color: var(--color-text-maxcontrast);
}

ins {
	text-decoration: none;
}
</style>
