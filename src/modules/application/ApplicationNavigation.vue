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
				<template v-for="child in item.children" :key="child.id">
					<NcAppNavigationItem :name="itemName(child)"
						:to="location(child).to"
						:href="location(child).href"
						:data-cy="'application-menu-item-' + child.id" />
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
import { NcAppNavigation, NcAppNavigationItem } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { emit } from '@nextcloud/event-bus'
import HomeOutline from 'vue-material-design-icons/HomeOutline.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import { menuItemLocation, menuTree } from './applicationShell.js'

export default {
	name: 'ApplicationNavigation',

	components: {
		NcAppNavigation,
		NcAppNavigationItem,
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
	},

	data() {
		return {
			fetchedItems: [],
			loadFailed: false,
		}
	},

	computed: {
		tree() {
			return menuTree(this.items ?? this.fetchedItems)
		},
	},

	watch: {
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
		editApplication() {
			emit('tables:context:edit', this.contextId)
		},
	},
}
</script>
