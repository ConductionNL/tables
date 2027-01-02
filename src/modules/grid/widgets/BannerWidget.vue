<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard class="banner-widget" :type="variant" :heading="heading">
		<template v-if="icon" #icon>
			<NamedIcon :name="icon" :size="20" />
		</template>
		<p v-if="settings.text" class="banner-widget__text">
			{{ settings.text }}
		</p>
		<template v-if="hasLink" #actions>
			<NcButton :to="linkTo" :href="linkHref" :target="isExternal ? '_blank' : undefined" :rel="isExternal ? 'noopener noreferrer' : undefined">
				{{ settings.linkLabel || t('tables', 'Open') }}
			</NcButton>
		</template>
	</NcNoteCard>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { useTablesStore } from '../../../store/store.js'
import { resolveLinkTarget } from '../linkTarget.js'
import NamedIcon from '../../../shared/components/ncIconPicker/NamedIcon.vue'
import { serverPath, widgetLink } from '../widgetLink.js'

// The types of a note card, so the banner stays readable in light, dark and high contrast
const VARIANTS = ['info', 'success', 'warning', 'error', 'neutral']

export default {
	name: 'BannerWidget',
	components: {
		NamedIcon,
		NcButton,
		NcNoteCard,
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// The widget's icon, passed only when the widget has no title that already shows it
		icon: {
			type: String,
			default: null,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		...mapState(useTablesStore, ['getContext', 'tables', 'views', 'activeContextId']),
		variant() {
			return VARIANTS.includes(this.settings.variant) ? this.settings.variant : 'info'
		},
		heading() {
			return (this.settings.heading ?? '').trim() || (this.editable ? t('tables', 'Untitled banner') : '')
		},
		// A chosen target (page by slug, table, view) wins over a typed address
		chosenTarget() {
			if (!this.settings.link?.kind) {
				return null
			}
			return resolveLinkTarget(this.settings.link, {
				tables: this.tables,
				views: this.views,
				context: this.getContext(this.activeContextId),
				contextId: this.activeContextId,
			})
		},
		typedLink() {
			return this.settings.link?.kind ? null : widgetLink(this.settings.linkUrl)
		},
		isExternal() {
			return this.chosenTarget?.href !== undefined || this.typedLink?.external === true
		},
		hasLink() {
			return this.chosenTarget !== null || this.typedLink !== null
		},
		linkTo() {
			return this.chosenTarget?.to
		},
		linkHref() {
			if (this.chosenTarget !== null) {
				return this.chosenTarget.href
			}
			if (this.typedLink === null) {
				return undefined
			}
			return this.typedLink.external ? this.typedLink.url : generateUrl(serverPath(this.typedLink.url, getRootUrl()))
		},
	},
}
</script>

<style lang="scss" scoped>
.banner-widget {
	height: 100%;
	margin: 0;
	box-sizing: border-box;
	overflow: auto;

	&__text {
		margin: 0;
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
}
</style>
