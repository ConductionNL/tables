<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcCard class="tile-widget"
		:label="settings.heading ?? ''"
		:description="settings.text || undefined"
		:to="target?.to"
		:href="target?.href"
		:target="target?.href ? '_blank' : undefined">
		<template v-if="svg" #icon>
			<NcIconSvgWrapper :svg="svg" :size="32" />
		</template>
		<p v-if="!target && editable" class="tile-widget__empty">
			{{ emptyText }}
		</p>
	</NcCard>
</template>

<script>
import { NcIconSvgWrapper } from '@nextcloud/vue'
import NcCard from '../../../shared/components/ncVue/NcCard.vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useTablesStore } from '../../../store/store.js'
import svgHelper from '../../../shared/components/ncIconPicker/mixins/svgHelper.js'
import { brokenLinkText, resolveLinkTarget } from '../linkTarget.js'

/**
 * A tile: an icon, a title and a short text that together open a page of the
 * application, a table, a view or a URL. A tile whose target the viewer cannot open
 * shows its title without a link.
 */
export default {
	name: 'TileWidget',
	components: { NcCard, NcIconSvgWrapper },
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
		// What a manager sees on a tile that opens nothing
		emptyText() {
			return this.settings.link?.broken ? brokenLinkText() : t('tables', 'Choose what this tile opens')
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
	height: 100%;
	box-sizing: border-box;
}

.tile-widget__empty {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
</style>
