<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar v-if="target"
		:name="target.title"
		:subname="t('tables', 'Row details')"
		:active="activeTab"
		data-cy="detailRowSidebar"
		@update:active="requestedTab = $event"
		@close="target = null">
		<NcAppSidebarTab v-if="tab('activity').visible"
			id="activity"
			:order="tab('activity').order"
			:name="t('tables', 'Activity')">
			<template #icon>
				<LightningBoltOutline :size="20" />
			</template>
			<RowActivity :table-id="target.tableId"
				:row-id="target.rowId"
				:columns="target.columns" />
		</NcAppSidebarTab>
		<NcAppSidebarTab v-if="tab('relations').visible && relationCount > 0"
			id="relations"
			:order="tab('relations').order"
			:name="t('tables', 'Related rows')">
			<template #icon>
				<LinkVariant :size="20" />
			</template>
			<RowRelations :relations="shownRelations" :context="target.context" />
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script>
import { NcAppSidebar, NcAppSidebarTab } from '@nextcloud/vue'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { translate as t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import LightningBoltOutline from 'vue-material-design-icons/LightningBoltOutline.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import RowActivity from './RowActivity.vue'
import RowRelations from './RowRelations.vue'

// The tabs a detail page has, in their default order
export const SIDEBAR_TABS = ['relations', 'activity']

export const OPEN_ROW_ACTIVITY = 'tables:detail-row:open-activity'
export const CLOSE_ROW_ACTIVITY = 'tables:detail-row:close-activity'

/**
 * The sidebar of a detail page: the activity of the open row and, when it has any, the
 * rows it relates to and the rows that relate to it. It sits next to the app
 * content, so the detail page opens it through the event bus.
 */
export default {
	name: 'DetailRowSidebar',

	components: {
		LightningBoltOutline,
		LinkVariant,
		NcAppSidebar,
		NcAppSidebarTab,
		RowActivity,
		RowRelations,
	},

	data() {
		return {
			target: null,
			requestedTab: null,
			relations: { outgoing: [], incoming: [] },
		}
	},

	computed: {
		/**
		 * The tabs of the detail page in the order it shows them, by name: the tabs its
		 * sidebar setting lists first, then the others in the default order, visible.
		 */
		tabs() {
			const listed = Array.isArray(this.target?.sidebar) ? this.target.sidebar : []
			const names = [...listed.map(tab => tab.tab), ...SIDEBAR_TABS.filter(name => !listed.some(tab => tab.tab === name))]
			return Object.fromEntries(names.map((name, order) => {
				const setting = listed.find(tab => tab.tab === name)
				return [name, { order, visible: setting?.visible ?? true, columnIds: setting?.columnIds ?? [] }]
			}))
		},
		// A relations tab that names columns shows only the groups of those columns
		shownRelations() {
			const columnIds = this.tab('relations').columnIds
			if (columnIds.length === 0) {
				return this.relations
			}
			return {
				outgoing: this.relations.outgoing.filter(group => columnIds.includes(group.columnId)),
				incoming: this.relations.incoming,
			}
		},
		relationCount() {
			return [...this.shownRelations.outgoing, ...this.shownRelations.incoming].reduce((sum, group) => sum + group.total, 0)
		},
		// The tab the sidebar was opened on or the user chose, else the first tab it shows
		activeTab() {
			const shown = ['activity', 'relations'].filter(name => this.tab(name).visible && (name !== 'relations' || this.relationCount > 0))
			shown.sort((a, b) => this.tab(a).order - this.tab(b).order)
			if (shown.includes(this.requestedTab)) {
				return this.requestedTab
			}
			return shown[0] ?? 'activity'
		},
	},

	watch: {
		// The sidebar belongs to one row: it closes when the page moves to another row or away
		'$route.params.rowId'(rowId) {
			if (this.target && Number(rowId) !== this.target.rowId) {
				this.target = null
			}
		},
	},

	mounted() {
		subscribe(OPEN_ROW_ACTIVITY, this.open)
		subscribe(CLOSE_ROW_ACTIVITY, this.close)
	},

	beforeUnmount() {
		unsubscribe(OPEN_ROW_ACTIVITY, this.open)
		unsubscribe(CLOSE_ROW_ACTIVITY, this.close)
	},

	methods: {
		t,
		tab(name) {
			return this.tabs[name] ?? { order: SIDEBAR_TABS.length, visible: true, columnIds: [] }
		},
		open(target) {
			this.target = target
			this.requestedTab = target.tab ?? null
			this.loadRelations(target)
		},
		async loadRelations(target) {
			this.relations = { outgoing: [], incoming: [] }
			try {
				const url = generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/relations', { tableId: target.tableId, rowId: target.rowId })
				const relations = (await axios.get(url)).data.ocs.data
				if (this.target?.tableId === target.tableId && this.target?.rowId === target.rowId) {
					this.relations = relations
				}
			} catch (e) {
				// Without relations the tab stays hidden
			}
		},
		close() {
			this.target = null
		},
	},
}
</script>
