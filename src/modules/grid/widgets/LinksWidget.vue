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
			<template v-for="(item, index) in items" :key="index">
				<NcListItem v-if="item.target"
					:name="item.label"
					:to="item.target.to"
					:href="item.target.href"
					:target="item.target.href ? '_blank' : undefined"
					compact
					one-line />
				<li v-else class="links-widget__broken" data-cy="linksWidgetBroken">
					<span class="links-widget__broken-label">{{ item.label }}</span>
					{{ brokenLinkText() }}
				</li>
			</template>
		</ul>
		<p v-else-if="editable" class="links-widget__empty">
			{{ t('tables', 'Add the links this list shows') }}
		</p>
	</nav>
</template>

<script>
import { NcListItem } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import { brokenLinkText, resolveLinkTarget } from '../linkTarget.js'

/**
 * A list of links, each to a page of the application, a table, a view or a URL. An item
 * whose target the viewer cannot open is left out of the list; while the page is edited, an
 * item whose target is gone shows that it is.
 */
export default {
	name: 'LinksWidget',
	components: { NcListItem },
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
				.map(item => ({ label: item.label, target: resolveLinkTarget(item.link, where), broken: item.link?.broken === true }))
				.filter(item => item.target !== null || (this.editable && item.broken))
		},
	},
	methods: {
		t,
		brokenLinkText,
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
		padding: 0;
	}

	&__empty,
	&__broken {
		color: var(--color-text-maxcontrast);
	}

	&__broken {
		padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
		list-style: none;
	}

	&__broken-label {
		display: block;
		color: var(--color-main-text);
	}
}
</style>
