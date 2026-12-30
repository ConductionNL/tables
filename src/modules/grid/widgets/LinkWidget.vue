<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="link-widget">
		<NcButton v-if="target"
			:variant="variant"
			:to="target.to"
			:href="target.href"
			:target="target.href ? '_blank' : undefined"
			:rel="target.href ? 'noopener noreferrer' : undefined">
			{{ settings.label }}
		</NcButton>
		<p v-else-if="editable && settings.link && settings.link.broken" class="link-widget__empty">
			{{ t('tables', 'What this link opened is gone. Choose what it opens now.') }}
		</p>
		<p v-else-if="editable" class="link-widget__empty">
			{{ t('tables', 'Choose what this link opens') }}
		</p>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { useTablesStore } from '../../../store/store.js'
import { resolveLinkTarget } from '../linkTarget.js'

const VARIANTS = ['primary', 'secondary', 'tertiary']

/**
 * One button to a page of the application (by slug), a table or a view (by id) or a URL.
 * A page the application does not hold, or a table or view the viewer cannot open, shows
 * no button.
 */
export default {
	name: 'LinkWidget',
	components: { NcButton },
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
		variant() {
			return VARIANTS.includes(this.settings.variant) ? this.settings.variant : 'secondary'
		},
		target() {
			return resolveLinkTarget(this.settings.link, {
				tables: this.tables,
				views: this.views,
				context: this.getContext(this.activeContextId),
				contextId: this.activeContextId,
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.link-widget {
	display: flex;
	align-items: center;
	height: 100%;
	padding: calc(2 * var(--default-grid-baseline));

	&__empty {
		color: var(--color-text-maxcontrast);
	}
}
</style>
