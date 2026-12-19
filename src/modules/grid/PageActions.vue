<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="runnable.length > 0" class="page-actions" data-cy="pageActions">
		<NcButton v-for="action in shown"
			:key="action.id"
			variant="secondary"
			:data-cy="'pageAction-' + action.id"
			@click="run(action)">
			<template v-if="action.icon" #icon>
				<NamedIcon :name="action.icon" :size="20" />
			</template>
			{{ action.label }}
		</NcButton>
		<NcActions v-if="collapsed.length > 0" :aria-label="t('tables', 'More actions')" data-cy="pageActionsMore">
			<NcActionButton v-for="action in collapsed"
				:key="action.id"
				:close-after-click="true"
				:data-cy="'pageAction-' + action.id"
				@click="run(action)">
				<template v-if="action.icon" #icon>
					<NamedIcon :name="action.icon" :size="20" />
				</template>
				{{ action.label }}
			</NcActionButton>
		</NcActions>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcActionButton, NcActions, NcButton } from '@nextcloud/vue'
import NamedIcon from '../../shared/components/ncIconPicker/NamedIcon.vue'
import { contextPages } from './gridLayout.js'

// More actions than this collapse into a menu
const MAX_BUTTONS = 3

/**
 * The actions of a page as buttons. An action opening a page names it by slug; a page
 * the user cannot see is not in the application, so its action is left out.
 */
export default {
	name: 'PageActions',
	components: {
		NamedIcon,
		NcActionButton,
		NcActions,
		NcButton,
	},
	props: {
		context: {
			type: Object,
			required: true,
		},
		actions: {
			type: Array,
			default: () => [],
		},
	},
	computed: {
		pagesBySlug() {
			return Object.fromEntries(contextPages(this.context).map(page => [page.slug, page]))
		},
		runnable() {
			return this.actions.filter(action => action.kind === 'open_page' && this.pagesBySlug[action.settings?.page])
		},
		shown() {
			return this.runnable.length > MAX_BUTTONS ? this.runnable.slice(0, MAX_BUTTONS - 1) : this.runnable
		},
		collapsed() {
			return this.runnable.length > MAX_BUTTONS ? this.runnable.slice(MAX_BUTTONS - 1) : []
		},
	},
	methods: {
		t,
		run(action) {
			const page = this.pagesBySlug[action.settings.page]
			this.$router.push({ name: 'contextPage', params: { contextId: this.context.id, pageId: page.id } })
		},
	},
}
</script>

<style lang="scss" scoped>
.page-actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
