<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppNavigation :aria-label="t('tables', 'Application menu')">
		<template #list>
			<NcAppNavigationItem v-for="item in tree"
				:key="item.id"
				:name="itemName(item)"
				:to="location(item).to"
				:href="location(item).href"
				:allow-collapse="item.children.length > 0"
				:open="item.children.length > 0"
				:data-cy="'application-menu-item-' + item.id">
				<template v-if="isStartPage(item)" #icon>
					<HomeOutline :size="20" />
				</template>
				<template v-if="counts[item.id] !== undefined" #counter>
					<NcCounterBubble :count="counts[item.id]" :data-cy="'application-menu-count-' + item.id" />
				</template>
				<template v-for="child in item.children" :key="child.id">
					<NcAppNavigationItem :name="itemName(child)"
						:to="location(child).to"
						:href="location(child).href"
						:data-cy="'application-menu-item-' + child.id">
						<template v-if="counts[child.id] !== undefined" #counter>
							<NcCounterBubble :count="counts[child.id]" :data-cy="'application-menu-count-' + child.id" />
						</template>
					</NcAppNavigationItem>
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem v-if="loadFailed"
				:name="t('tables', 'The menu could not be loaded')" />
		</template>
		<template v-if="canManage" #footer>
			<ul class="app-navigation-entry__settings">
				<NcAppNavigationItem :name="t('tables', 'Edit application')"
					data-cy="application-edit"
					@click.prevent="editApplication">
					<template #icon>
						<PencilOutline :size="20" />
					</template>
				</NcAppNavigationItem>
			</ul>
		</template>
	</NcAppNavigation>
</template>

<script>
import { NcAppNavigation, NcAppNavigationItem, NcCounterBubble } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { emit } from '@nextcloud/event-bus'
import HomeOutline from 'vue-material-design-icons/HomeOutline.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import { countTarget, menuItemLocation, menuTree } from './applicationShell.js'

export default {
	name: 'ApplicationNavigation',

	components: {
		NcAppNavigation,
		NcAppNavigationItem,
		NcCounterBubble,
		HomeOutline,
		PencilOutline,
	},

	props: {
		contextId: {
			type: Number,
			required: true,
		},
		startPageId: {
			type: Number,
			default: null,
		},
		canManage: {
			type: Boolean,
			default: false,
		},
		items: {
			type: Array,
			default: null,
		},
		/**
		 * The nodes of the application, keyed by relation id. A menu item that leads
		 * to one of its tables or views shows how many rows the user may read there.
		 */
		nodes: {
			type: Object,
			default: () => ({}),
		},
	},

	data() {
		return {
			fetchedItems: [],
			loadFailed: false,
			counts: {},
		}
	},

	computed: {
		tree() {
			return menuTree(this.items ?? this.fetchedItems)
		},
	},

	watch: {
		tree: {
			handler() {
				this.loadCounts()
			},
			immediate: true,
		},
		nodes() {
			this.loadCounts()
		},
		contextId: {
			handler() {
				if (this.items === null) {
					this.loadMenu()
				}
			},
			immediate: true,
		},
	},

	methods: {
		isStartPage(item) {
			return this.startPageId !== null && item.target?.pageId === this.startPageId
		},
		itemName(item) {
			return this.isStartPage(item) ? t('tables', 'Home') : item.displayTitle
		},
		location(item) {
			return menuItemLocation(item, this.contextId) ?? {}
		},
		async loadMenu() {
			this.loadFailed = false
			try {
				const response = await axios.get(generateOcsUrl('/apps/tables/api/2/applications/{contextId}/menu', { contextId: this.contextId }))
				this.fetchedItems = response.data.ocs.data
			} catch (e) {
				this.fetchedItems = []
				this.loadFailed = true
			}
		},
		async loadCounts() {
			const targets = this.tree.flatMap((item) => [item, ...item.children])
				.map((item) => ({ itemId: item.id, target: countTarget(item, this.nodes) }))
				.filter(({ target }) => target !== null)
			// the counts are read again only when the counted tables and views change
			const key = JSON.stringify(targets)
			if (key === this.countedKey) {
				return
			}
			this.countedKey = key
			// kept off the reactive data: only the newest request may set the counts
			const request = this.countRequest = (this.countRequest ?? 0) + 1
			const counts = {}
			let failed = false
			await Promise.all(targets.map(async ({ itemId, target }) => {
				try {
					// The rows listing needs a limit of at least 1; only its total is read.
					const response = await axios.get(generateOcsUrl('/apps/tables/api/2/{collection}/{id}/rows', target), { params: { limit: 1 } })
					counts[itemId] = response.data.ocs.data.total
				} catch (e) {
					// No count for a node the user cannot read; any other failure is read again next time.
					if (![403, 404].includes(e.response?.status)) {
						failed = true
					}
				}
			}))
			// an older request that answers last does not overwrite the counts of a newer one
			if (request === this.countRequest) {
				this.counts = counts
				if (failed) {
					this.countedKey = null
				}
			}
		},
		editApplication() {
			emit('tables:context:edit', this.contextId)
		},
	},
}
</script>
