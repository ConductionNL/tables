<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav class="quick-links-widget" :aria-label="t('tables', 'Quick links')">
		<template v-if="items.length > 0">
			<template v-for="(item, index) in items" :key="index">
				<NcButton v-if="item.target"
					variant="secondary"
					:to="item.target.to"
					:href="item.target.href"
					:target="item.target.href ? '_blank' : undefined"
					:rel="item.target.href ? 'noopener noreferrer' : undefined">
					<template v-if="svgs[item.icon]" #icon>
						<NcIconSvgWrapper :svg="svgs[item.icon]" />
					</template>
					{{ item.label }}
				</NcButton>
				<p v-else class="quick-links-widget__broken" data-cy="quickLinksWidgetBroken">
					<span class="quick-links-widget__broken-label">{{ item.label }}</span>
					{{ brokenLinkText() }}
				</p>
			</template>
		</template>
		<p v-else-if="editable" class="quick-links-widget__empty">
			{{ t('tables', 'Add the links this row shows') }}
		</p>
	</nav>
</template>

<script>
import { NcButton, NcIconSvgWrapper } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import svgHelper from '../../../shared/components/ncIconPicker/mixins/svgHelper.js'
import { brokenLinkText, resolveLinkTarget } from '../linkTarget.js'

/**
 * A row of buttons with an icon, each to a page of the application, a table, a view or
 * a URL. An item whose target the viewer cannot open is left out of the row; while the page
 * is edited, an item whose target is gone shows that it is.
 */
export default {
	name: 'QuickLinksWidget',
	components: { NcButton, NcIconSvgWrapper },
	mixins: [svgHelper],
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
	data() {
		return {
			svgs: {},
		}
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
				.map(item => ({ label: item.label, icon: item.icon ?? '', target: resolveLinkTarget(item.link, where), broken: item.link?.broken === true }))
				.filter(item => item.target !== null || (this.editable && item.broken))
		},
	},
	watch: {
		items: {
			immediate: true,
			handler(items) {
				for (const { icon } of items) {
					if (icon && !(icon in this.svgs)) {
						this.svgs[icon] = null
						this.getContextIcon(icon).then(svg => { this.svgs[icon] = svg })
					}
				}
			},
		},
	},
	methods: {
		t,
		brokenLinkText,
	},
}
</script>

<style lang="scss" scoped>
.quick-links-widget {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));
	height: 100%;
	padding: calc(2 * var(--default-grid-baseline));

	&__empty,
	&__broken {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	&__broken-label {
		display: block;
		color: var(--color-main-text);
	}
}
</style>
