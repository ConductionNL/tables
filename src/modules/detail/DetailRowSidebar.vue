<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar v-if="target"
		:name="target.title"
		:subname="t('tables', 'Row details')"
		active="activity"
		data-cy="detailRowSidebar"
		@close="target = null">
		<NcAppSidebarTab id="activity"
			:order="0"
			:name="t('tables', 'Activity')">
			<template #icon>
				<LightningBoltOutline :size="20" />
			</template>
			<RowActivity :table-id="target.tableId"
				:row-id="target.rowId"
				:columns="target.columns" />
		</NcAppSidebarTab>
		<NcAppSidebarTab v-if="relationCount > 0"
			id="relations"
			:order="1"
			:name="t('tables', 'Related rows')">
			<template #icon>
				<LinkVariant :size="20" />
			</template>
			<RowRelations :relations="relations" :context="target.context" />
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
			relations: { outgoing: [], incoming: [] },
		}
	},

	computed: {
		relationCount() {
			return [...this.relations.outgoing, ...this.relations.incoming].reduce((sum, group) => sum + group.total, 0)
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
		open(target) {
			this.target = target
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
