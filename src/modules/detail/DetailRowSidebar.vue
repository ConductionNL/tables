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
	</NcAppSidebar>
</template>

<script>
import { NcAppSidebar, NcAppSidebarTab } from '@nextcloud/vue'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { translate as t } from '@nextcloud/l10n'
import LightningBoltOutline from 'vue-material-design-icons/LightningBoltOutline.vue'
import RowActivity from './RowActivity.vue'

export const OPEN_ROW_ACTIVITY = 'tables:detail-row:open-activity'
export const CLOSE_ROW_ACTIVITY = 'tables:detail-row:close-activity'

/**
 * The sidebar of a detail page: the activity of the open row. It sits next to the app
 * content, so the detail page opens it through the event bus.
 */
export default {
	name: 'DetailRowSidebar',

	components: {
		LightningBoltOutline,
		NcAppSidebar,
		NcAppSidebarTab,
		RowActivity,
	},

	data() {
		return {
			target: null,
		}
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
		},
		close() {
			this.target = null
		},
	},
}
</script>
