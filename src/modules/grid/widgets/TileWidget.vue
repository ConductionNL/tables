<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<component :is="target ? (target.href ? 'a' : 'router-link') : 'div'"
		class="tile-widget"
		:class="{ 'tile-widget--link': target }"
		v-bind="linkAttributes">
		<NcIconSvgWrapper v-if="svg" class="tile-widget__icon" :svg="svg" :size="32" />
		<span class="tile-widget__heading">{{ settings.heading }}</span>
		<span v-if="settings.text" class="tile-widget__text">{{ settings.text }}</span>
		<span v-if="!target && editable" class="tile-widget__empty">
			{{ t('tables', 'Choose what this tile opens') }}
		</span>
	</component>
</template>

<script>
import { NcIconSvgWrapper } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import svgHelper from '../../../shared/components/ncIconPicker/mixins/svgHelper.js'
import { resolveLinkTarget } from '../linkTarget.js'

/**
 * A tile: an icon, a title and a short text that together open a page of the
 * application, a table, a view or a URL. A tile whose target the viewer cannot open
 * shows its title without a link.
 */
export default {
	name: 'TileWidget',
	components: { NcIconSvgWrapper },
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
			svg: null,
		}
	},
	computed: {
		...mapState(useTablesStore, ['getContext', 'tables', 'views', 'activeContextId']),
		target() {
			return resolveLinkTarget(this.settings.link, {
				tables: this.tables,
				views: this.views,
				context: this.getContext(this.activeContextId),
				contextId: this.activeContextId,
			})
		},
		linkAttributes() {
			if (!this.target) {
				return {}
			}
			return this.target.href
				? { href: this.target.href, target: '_blank', rel: 'noopener noreferrer' }
				: { to: this.target.to }
		},
	},
	watch: {
		'settings.icon': {
			immediate: true,
			async handler(icon) {
				this.svg = icon ? await this.getContextIcon(icon) : null
			},
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.tile-widget {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	height: 100%;
	padding: calc(3 * var(--default-grid-baseline));
	border-radius: var(--border-radius-large);
	background-color: var(--color-background-dark);
	color: var(--color-main-text);

	&--link:hover,
	&--link:focus-visible {
		background-color: var(--color-background-hover);
	}

	&__icon {
		align-self: flex-start;
	}

	&__heading {
		font-weight: bold;
	}

	&__text,
	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
