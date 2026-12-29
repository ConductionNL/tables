<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav class="menu-widget" :class="'menu-widget--' + layout" :aria-label="t('tables', 'Menu of the application')">
		<NcEmptyContent v-if="loaded && entries.length === 0"
			:name="t('tables', 'This application has no menu yet')" />
		<ul v-else-if="layout === 'list'" class="menu-widget__list">
			<NcListItem v-for="entry in entries"
				:key="entry.id"
				:name="entry.title"
				:to="entry.to"
				:href="entry.href"
				:target="entry.href ? '_blank' : undefined"
				compact
				one-line />
		</ul>
		<template v-else>
			<NcButton v-for="entry in entries"
				:key="entry.id"
				variant="secondary"
				:to="entry.to"
				:href="entry.href"
				:target="entry.href ? '_blank' : undefined"
				:rel="entry.href ? 'noopener noreferrer' : undefined">
				{{ entry.title }}
			</NcButton>
		</template>
	</nav>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcListItem } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { nodeTarget } from '../gridLayout.js'

/**
 * The top level of the application menu on the page, as a list or a row of buttons. It
 * reads the menu the server serves to this user, so it changes when the menu changes and
 * shows only the items the user may open.
 */
export default {
	name: 'MenuWidget',
	components: { NcButton, NcEmptyContent, NcListItem },
	props: {
		settings: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			items: [],
			loaded: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['getContext', 'activeContextId']),
		layout() {
			return this.settings.layout === 'buttons' ? 'buttons' : 'list'
		},
		entries() {
			const nodes = this.getContext(this.activeContextId)?.nodes ?? {}
			return this.items
				.filter(item => item.parentId === null)
				.map(item => ({ id: item.id, title: item.displayTitle, ...this.route(item.target, nodes) }))
				.filter(entry => entry.to || entry.href)
		},
	},
	watch: {
		activeContextId: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		async load() {
			if (!this.activeContextId) {
				return
			}
			try {
				const response = await axios.get(generateOcsUrl('/apps/tables/api/2/contexts/{contextId}/menu', { contextId: this.activeContextId }))
				const data = response.data?.ocs?.data
				this.items = Array.isArray(data) ? data : (data?.menu ?? [])
			} catch (e) {
				this.items = []
			}
			this.loaded = true
		},
		/**
		 * @param {object|null} target the target of a menu item
		 * @param {object} nodes the nodes of the application by relation id
		 * @return {{to?: string, href?: string}} where the item leads
		 */
		route(target, nodes) {
			if (target?.url) {
				return { href: target.url }
			}
			if (target?.pageId) {
				return { to: '/application/' + this.activeContextId + '/page/' + target.pageId }
			}
			const node = target?.nodeRelId ? nodeTarget(nodes[target.nodeRelId]) : null
			return node ? { to: '/' + node.type + '/' + node.id } : {}
		},
	},
}
</script>

<style lang="scss" scoped>
.menu-widget {
	height: 100%;
	padding: calc(2 * var(--default-grid-baseline));
	overflow: auto;

	&--buttons {
		display: flex;
		flex-wrap: wrap;
		align-content: flex-start;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__list {
		padding: 0;
	}
}
</style>
