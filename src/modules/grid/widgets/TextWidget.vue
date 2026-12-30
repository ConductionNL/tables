<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-widget">
		<NcRichText v-if="isMarkdown && hasText"
			class="text-widget__markdown"
			:text="markdownText"
			use-markdown
			use-extended-markdown
			:reference-limit="0" />
		<p v-for="(paragraph, index) in plainParagraphs" :key="index" class="text-widget__paragraph">
			{{ paragraph }}
		</p>
		<p v-if="!hasText && editable" class="text-widget__empty">
			{{ t('tables', 'No description yet') }}
		</p>
	</div>
</template>

<script>
import NcRichText from '@nextcloud/vue/components/NcRichText'

export default {
	name: 'TextWidget',
	components: {
		NcRichText,
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// Placeholders that prompt for content only show while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		text() {
			return String(this.settings.text ?? '')
		},
		hasText() {
			return this.text.trim() !== ''
		},
		// Images would load from any address the text names, so an image becomes a link to it
		markdownText() {
			return this.text.replaceAll('![', '\\![')
		},
		// Settings stored before the format existed are plain text
		isMarkdown() {
			return this.settings.format === 'markdown'
		},
		plainParagraphs() {
			if (this.isMarkdown) {
				return []
			}
			return this.text
				.split(/\n\s*\n/)
				.map(paragraph => paragraph.trim())
				.filter(paragraph => paragraph !== '')
		},
	},
}
</script>

<style lang="scss" scoped>
.text-widget {
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));

	&__paragraph {
		margin: 0 0 calc(2 * var(--default-grid-baseline));
		white-space: pre-wrap;
	}

	&__markdown {
		overflow-wrap: anywhere;
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
