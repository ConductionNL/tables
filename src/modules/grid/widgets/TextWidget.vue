<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-widget">
		<NcRichText v-if="text !== ''"
			class="text-widget__text"
			:text="text"
			use-markdown
			autolink
			data-cy="textWidgetText" />
		<p v-else-if="editable" class="text-widget__empty">
			{{ t('tables', 'No description yet') }}
		</p>
	</div>
</template>

<script>
import { NcRichText } from '@nextcloud/vue'

/**
 * Shows a text the builder writes in Markdown: paragraphs, bold, italic, lists and links.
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
	},
}
</script>

<style lang="scss" scoped>
.text-widget {
	padding: calc(3 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));

	&__text :deep(p) {
		margin: 0 0 calc(2 * var(--default-grid-baseline));
	}

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
