<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="dashboard-widget" data-cy="dashboardWidget">
		<NcLoadingIcon v-if="loading" :size="32" />
		<NcEmptyContent v-else-if="unavailable" :name="t('tables', 'This Dashboard widget is not available')" />
		<NcEmptyContent v-else-if="items.length === 0" :name="t('tables', 'Nothing to show')" />
		<ul v-else class="dashboard-widget__items">
			<NcListItem v-for="item in items"
				:key="item.sinceId || item.title"
				:name="item.title"
				:details="item.subtitle"
				:href="item.link || undefined"
				data-cy="dashboardWidgetItem">
				<template v-if="item.iconUrl" #icon>
					<img class="dashboard-widget__icon" :src="item.iconUrl" alt="">
				</template>
			</NcListItem>
		</ul>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { NcEmptyContent, NcListItem, NcLoadingIcon } from '@nextcloud/vue'

/**
 * The items of a Nextcloud Dashboard widget for the person who views the page,
 * read through the Dashboard API by the id in the widget's settings.
 */
export default {
	name: 'DashboardWidget',
	components: { NcEmptyContent, NcListItem, NcLoadingIcon },
	props: {
		settings: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			items: [],
			loading: false,
			unavailable: false,
			request: 0,
		}
	},
	computed: {
		widgetId() {
			return String(this.settings.widgetId ?? '')
		},
		limit() {
			return Number(this.settings.limit) || 7
		},
	},
	watch: {
		widgetId: 'load',
		limit: 'load',
	},
	mounted() {
		this.load()
	},
	methods: {
		t,
		async load() {
			const request = ++this.request
			this.unavailable = false
			if (this.widgetId === '') {
				this.items = []
				this.unavailable = true
				return
			}
			this.loading = true
			try {
				const url = generateOcsUrl('/apps/tables/api/2/dashboard-widgets/{widgetId}/items', { widgetId: this.widgetId })
				const response = await axios.get(url, { params: { limit: this.limit } })
				if (request === this.request) {
					this.items = response.data.ocs.data
				}
			} catch (e) {
				if (request === this.request) {
					this.items = []
					this.unavailable = true
				}
			} finally {
				if (request === this.request) {
					this.loading = false
				}
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.dashboard-widget__items {
	list-style: none;
	margin: 0;
	padding: 0;
}

.dashboard-widget__icon {
	width: 32px;
	height: 32px;
	object-fit: contain;
}
</style>
