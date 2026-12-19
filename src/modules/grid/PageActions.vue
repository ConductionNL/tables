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
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { NcActionButton, NcActions, NcButton } from '@nextcloud/vue'
import NamedIcon from '../../shared/components/ncIconPicker/NamedIcon.vue'
import { contextPages } from './gridLayout.js'
import { NODE_TYPE_TABLE } from '../../shared/constants.ts'

// More actions than this collapse into a menu
const MAX_BUTTONS = 3

/**
 * The actions of a page as buttons. An action opening a page names it by slug; a page
 * the user cannot see is not in the application, so its action is left out. An action
 * setting a value shows only when the page is opened with a row. An action creating a
 * row shows whenever its table or view is in the application.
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
	emits: ['done'],
	computed: {
		pagesBySlug() {
			return Object.fromEntries(contextPages(this.context).map(page => [page.slug, page]))
		},
		// A set value action needs the row the page is opened with
		rowId() {
			const rowId = Number(this.$route?.params?.rowId)
			return Number.isInteger(rowId) && rowId > 0 ? rowId : null
		},
		runnable() {
			return this.actions.filter(action => {
				if (action.kind === 'open_page') {
					return !!this.pagesBySlug[action.settings?.page]
				}
				if (action.kind === 'set_value') {
					return this.rowId !== null && !!this.context.nodes?.[action.settings?.nodeRelId]
				}
				if (action.kind === 'create_row') {
					return !!this.context.nodes?.[action.settings?.nodeRelId]
				}
				return false
			})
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
		async run(action) {
			if (action.kind === 'set_value') {
				await this.setValue(action)
				return
			}
			if (action.kind === 'create_row') {
				await this.createRow(action)
				return
			}
			const page = this.pagesBySlug[action.settings.page]
			this.$router.push({ name: 'contextPage', params: { contextId: this.context.id, pageId: page.id } })
		},
		/**
		 * Adds a row with the configured values through the rows route, so its permission
		 * checks apply, then opens the new row on the configured page, if any.
		 *
		 * @param {object} action the action
		 */
		async createRow(action) {
			const node = this.context.nodes[action.settings.nodeRelId]
			const collection = node.node_type === NODE_TYPE_TABLE ? 'tables' : 'views'
			const data = Object.fromEntries((action.settings.values ?? []).map(cell => [cell.columnId, cell.value]))
			let rowId
			try {
				const res = await axios.post(generateOcsUrl('/apps/tables/api/2/{collection}/{nodeId}/rows', { collection, nodeId: node.node_id }), { data })
				rowId = res.data?.ocs?.data?.id
			} catch (e) {
				showError(e.response?.status === 403
					? t('tables', 'You may not add rows here.')
					: t('tables', 'Could not run {label}.', { label: action.label }))
				return
			}
			showSuccess(t('tables', '{label}: done', { label: action.label }))
			this.$emit('done', action)
			const page = this.pagesBySlug[action.settings.page]
			if (page && rowId) {
				this.$router.push({ name: 'contextPageRow', params: { contextId: this.context.id, pageId: page.id, rowId } })
			}
		},
		/**
		 * Writes one value of the current row through the rows route, so its permission
		 * checks apply.
		 *
		 * @param {object} action the action
		 */
		async setValue(action) {
			const node = this.context.nodes[action.settings.nodeRelId]
			const collection = node.node_type === NODE_TYPE_TABLE ? 'tables' : 'views'
			try {
				await axios.put(generateOcsUrl('/apps/tables/api/2/{collection}/{nodeId}/rows/{rowId}', { collection, nodeId: node.node_id, rowId: this.rowId }), {
					data: [{ columnId: action.settings.columnId, value: action.settings.value }],
				})
				showSuccess(t('tables', '{label}: done', { label: action.label }))
				this.$emit('done', action)
			} catch (e) {
				showError(e.response?.status === 403
					? t('tables', 'You may not change this row.')
					: t('tables', 'Could not run {label}.', { label: action.label }))
			}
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
