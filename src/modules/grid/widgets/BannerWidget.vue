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
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard } from '@nextcloud/vue'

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
		isExternal() {
			return /^https?:\/\//i.test(this.settings.linkUrl ?? '')
		},
		hasLink() {
			return this.isExternal || /^\/(?!\/)/.test(this.settings.linkUrl ?? '')
		},
		linkUrl() {
			return this.isExternal ? this.settings.linkUrl : generateUrl(this.settings.linkUrl)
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
