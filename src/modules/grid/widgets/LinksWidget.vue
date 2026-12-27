<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav class="links-widget" :aria-label="settings.heading || t('tables', 'Links')">
		<h3 v-if="settings.heading" class="links-widget__heading">
			{{ settings.heading }}
		</h3>
		<ul v-if="items.length > 0" class="links-widget__list">
			<li v-for="(item, index) in items" :key="index">
				<a v-if="item.target.href"
					:href="item.target.href"
					target="_blank"
					rel="noopener noreferrer">{{ item.label }}</a>
				<router-link v-else :to="item.target.to">
					{{ item.label }}
				</router-link>
			</li>
		</ul>
		<p v-else-if="editable" class="links-widget__empty">
			{{ t('tables', 'Add the links this list shows') }}
		</p>
	</nav>
</template>

<script>
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { resolveLinkTarget } from '../linkTarget.js'

/**
 * A list of links, each to a page of the application, a table, a view or a URL. An item
 * whose target the viewer cannot open is left out of the list.
 */
export default {
	name: 'LinksWidget',
	props: {
		settings: {
			type: Object,
			required: true,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		...mapState(useTablesStore, ['getContext', 'tables', 'views', 'activeContextId']),
		items() {
			const where = {
				tables: this.tables,
				views: this.views,
				context: this.getContext(this.activeContextId),
				contextId: this.activeContextId,
			}
			return (this.settings.items ?? [])
				.map(item => ({ label: item.label, target: resolveLinkTarget(item.link, where) }))
				.filter(item => item.target !== null)
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.links-widget {
	height: 100%;
	padding: calc(2 * var(--default-grid-baseline));
	overflow: auto;

	&__heading {
		margin-top: 0;
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);

		a {
			text-decoration: underline;
		}
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
