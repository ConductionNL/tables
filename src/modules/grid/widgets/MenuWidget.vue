<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav class="menu-widget" :class="'menu-widget--' + layout" :aria-label="t('tables', 'Menu of the application')">
		<NcEmptyContent v-if="failed"
			:name="t('tables', 'The menu could not be loaded')" />
		<NcEmptyContent v-else-if="loaded && entries.length === 0"
			:name="t('tables', 'This application has no menu yet')" />
		<ul v-else-if="layout === 'list'" class="menu-widget__list">
			<template v-for="entry in entries" :key="entry.id">
				<NcListItem v-if="entry.to || entry.href"
					:name="entry.title"
					:to="entry.to"
					:href="entry.href"
					:target="entry.href ? '_blank' : undefined"
					compact
					one-line>
					<template v-if="editable" #indicator>
						<LimitedMarker :groups="entry.item.groups ?? null" />
					</template>
					<template v-if="editable" #actions>
						<NcActionButton :data-cy="'menuItemGroupsOpen-' + entry.id" @click="editing = entry.item">
							<template #icon>
								<AccountGroupOutline :size="20" />
							</template>
							{{ t('tables', 'Visible to') }}
						</NcActionButton>
					</template>
				</NcListItem>
				<li v-else class="menu-widget__group-title" data-cy="menuWidgetGroup">
					{{ entry.title }}
					<LimitedMarker v-if="editable" :groups="entry.item.groups ?? null" />
				</li>
				<NcListItem v-for="child in entry.children"
					:key="child.id"
					class="menu-widget__child"
					:name="child.title"
					:to="child.to"
					:href="child.href"
					:target="child.href ? '_blank' : undefined"
					compact
					one-line>
					<template v-if="editable" #indicator>
						<LimitedMarker :groups="child.item.groups ?? null" />
					</template>
				</NcListItem>
			</template>
		</ul>
		<template v-else>
			<span v-for="entry in entries" :key="entry.id" class="menu-widget__button">
				<NcButton v-if="entry.to || entry.href"
					variant="secondary"
					:to="entry.to"
					:href="entry.href"
					:target="entry.href ? '_blank' : undefined"
					:rel="entry.href ? 'noopener noreferrer' : undefined">
					{{ entry.title }}
				</NcButton>
				<NcActions v-if="entry.children.length > 0"
					:menu-name="entry.to || entry.href ? undefined : entry.title"
					:aria-label="entry.title"
					data-cy="menuWidgetGroup"
					variant="secondary">
					<template v-for="child in entry.children" :key="child.id">
						<NcActionRouter v-if="child.to" :to="child.to">
							{{ child.title }}
						</NcActionRouter>
						<NcActionLink v-else :href="child.href" target="_blank">
							{{ child.title }}
						</NcActionLink>
					</template>
				</NcActions>
				<template v-if="editable">
					<LimitedMarker :groups="entry.item.groups ?? null" />
					<NcButton variant="tertiary"
						:aria-label="t('tables', 'Who sees {title}', { title: entry.title })"
						:data-cy="'menuItemGroupsOpen-' + entry.id"
						@click="editing = entry.item">
						<template #icon>
							<AccountGroupOutline :size="20" />
						</template>
					</NcButton>
				</template>
			</span>
		</template>
		<MenuItemGroups v-if="editing"
			:context-id="activeContextId"
			:item="editing"
			@saved="load"
			@close="editing = null" />
	</nav>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { NcActionButton, NcActionLink, NcActionRouter, NcActions, NcButton, NcEmptyContent, NcListItem } from '@nextcloud/vue'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import LimitedMarker from '../../../shared/components/ncGroupsField/LimitedMarker.vue'
import MenuItemGroups from '../../modals/MenuItemGroups.vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { menuItemLocation, menuTree } from '../../application/applicationShell.js'

/**
 * The application menu on the page, as a list or a row of buttons, with each group under its title. It
 * reads the menu the server serves to this user, so it changes when the menu changes and
 * shows only the items the user may open.
 */
export default {
	name: 'MenuWidget',
	components: { AccountGroupOutline, LimitedMarker, MenuItemGroups, NcActionButton, NcActionLink, NcActionRouter, NcActions, NcButton, NcEmptyContent, NcListItem },
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// Whether the page is edited, so a manager can choose who sees each item
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			items: [],
			loaded: false,
			failed: false,
			editing: null,
		}
	},
	computed: {
		...mapState(useTablesStore, ['activeContextId']),
		layout() {
			return this.settings.layout === 'buttons' ? 'buttons' : 'list'
		},
		// The menu in its two levels: an item that leads somewhere, or a group with the items under it. A group
		// chosen in the settings narrows the menu to that group.
		entries() {
			const group = (this.settings.group ?? '').trim()
			return menuTree(this.items)
				.filter(item => group === '' || item.displayTitle === group)
				.map(item => ({ ...this.entryOf(item), children: item.children.map(this.entryOf).filter(child => child.to || child.href) }))
				.filter(entry => entry.to || entry.href || entry.children.length > 0)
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
				const response = await axios.get(generateOcsUrl('/apps/tables/api/2/applications/{contextId}/menu', { contextId: this.activeContextId }))
				const data = response.data?.ocs?.data
				this.items = Array.isArray(data) ? data : (data?.menu ?? [])
				this.failed = false
			} catch (error) {
				console.error('Could not load the menu of the application', error)
				this.items = []
				this.failed = true
			}
			this.loaded = true
		},
		/**
		 * @param {object} item a menu item
		 * @return {{id: number, title: string, item: object, to?: object, href?: string}} the item with where it leads
		 */
		entryOf(item) {
			return { id: item.id, title: item.displayTitle, item, ...(menuItemLocation(item, this.activeContextId) ?? {}) }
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

	&__group-title {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		padding: calc(2 * var(--default-grid-baseline)) calc(2 * var(--default-grid-baseline)) var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
		font-weight: bold;
	}

	&__child {
		padding-inline-start: calc(4 * var(--default-grid-baseline));
	}

	&__button {
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
	}
}
</style>
