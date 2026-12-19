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
		<p v-else-if="editable" class="link-widget__empty">
			{{ t('tables', 'Choose what this link opens') }}
		</p>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { useTablesStore } from '../../../store/store.js'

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
			const { kind, target } = this.settings.link ?? {}
			if (kind === 'url') {
				return { href: target }
			}
			if (kind === 'table' || kind === 'view') {
				const list = kind === 'table' ? this.tables : this.views
				return list.some(node => String(node.id) === String(target)) ? { to: '/' + kind + '/' + target } : null
			}
			if (kind === 'page') {
				const context = this.getContext(this.activeContextId)
				const page = Object.values(context?.pages ?? {}).find(p => p.slug === target)
				return page ? { to: '/application/' + this.activeContextId + '/page/' + page.id } : null
			}
			return null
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
