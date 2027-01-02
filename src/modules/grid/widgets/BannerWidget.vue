<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard class="banner-widget" :type="variant" :heading="heading">
		<p v-if="settings.text" class="banner-widget__text">
			{{ settings.text }}
		</p>
		<template v-if="hasLink" #actions>
			<NcButton :href="linkUrl" :target="isExternal ? '_blank' : undefined" :rel="isExternal ? 'noopener noreferrer' : undefined">
				{{ settings.linkLabel || t('tables', 'Open') }}
			</NcButton>
		</template>
	</NcNoteCard>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import { serverPath, widgetLink } from '../widgetLink.js'

// The types of a note card, so the banner stays readable in light, dark and high contrast
const VARIANTS = ['info', 'success', 'warning', 'error', 'neutral']

export default {
	name: 'BannerWidget',
	components: {
		NcButton,
		NcNoteCard,
	},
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
		variant() {
			return VARIANTS.includes(this.settings.variant) ? this.settings.variant : 'info'
		},
		heading() {
			return (this.settings.heading ?? '').trim() || (this.editable ? t('tables', 'Untitled banner') : '')
		},
		link() {
			return widgetLink(this.settings.linkUrl)
		},
		isExternal() {
			return this.link?.external === true
		},
		hasLink() {
			return this.link !== null
		},
		linkUrl() {
			return this.link === null ? null : (this.link.external ? this.link.url : generateUrl(serverPath(this.link.url, getRootUrl())))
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
