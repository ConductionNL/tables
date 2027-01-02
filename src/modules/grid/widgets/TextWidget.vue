<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-widget">
		<NcRichText v-if="text !== ''"
			class="text-widget__text"
			:text="markdownText"
			use-markdown
			use-extended-markdown
			autolink
			:reference-limit="0"
			data-cy="textWidgetText" />
		<p v-else-if="editable" class="text-widget__empty">
			{{ t('tables', 'No description yet') }}
		</p>
	</div>
</template>

<script>
import { NcRichText } from '@nextcloud/vue'
import { imagesAsLinks } from '../../../shared/utils/markdownText.js'

/**
 * Shows a text the builder writes in Markdown: paragraphs, bold, italic, lists, links and
 * small tables. An image in the text becomes a link to it, so the page loads nothing from
 * an address the text names.
 */
export default {
	name: 'TextWidget',
	components: { NcRichText },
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
			return String(this.settings.text ?? '').trim()
		},
		// Images would load from any address the text names, so an image becomes a link to it
		markdownText() {
			return imagesAsLinks(this.text)
		},
	},
}
</script>

<style lang="scss" scoped>
.text-widget {
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));

	&__text {
		overflow-wrap: anywhere;
	}

	&__text :deep(p) {
		margin: 0 0 calc(2 * var(--default-grid-baseline));
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
