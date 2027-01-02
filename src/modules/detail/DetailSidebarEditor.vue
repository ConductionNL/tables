<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('tables', 'Sidebar')"
		size="normal"
		data-cy="detailSidebarEditor"
		@closing="$emit('close')">
		<p>{{ t('tables', 'Choose which tabs the sidebar of this page shows, and in which order.') }}</p>
		<ol class="sidebar-editor__tabs" @keydown.esc="closeFromSwitch">
			<li v-for="(tab, index) in tabs" :key="tab.tab" class="sidebar-editor__tab">
				<NcCheckboxRadioSwitch v-model="tab.visible" :data-cy="'sidebarTabVisible-' + tab.tab">
					{{ tabName(tab.tab) }}
				</NcCheckboxRadioSwitch>
				<NcSelect v-if="tab.tab === 'relations'"
					v-model="tab.columns"
					class="sidebar-editor__columns"
					:input-label="t('tables', 'Relation columns of this table it shows; none for all')"
					:options="relationColumns"
					label="title"
					multiple />
				<div class="sidebar-editor__move">
					<NcButton variant="tertiary"
						:aria-label="t('tables', 'Move {tab} up', { tab: tabName(tab.tab) })"
						:disabled="index === 0"
						@click="move(index, -1)">
						<template #icon>
							<ArrowUp :size="20" />
						</template>
					</NcButton>
					<NcButton variant="tertiary"
						:aria-label="t('tables', 'Move {tab} down', { tab: tabName(tab.tab) })"
						:disabled="index === tabs.length - 1"
						@click="move(index, 1)">
						<template #icon>
							<ArrowDown :size="20" />
						</template>
					</NcButton>
				</div>
			</li>
		</ol>
		<template #actions>
			<NcButton variant="primary" :disabled="saving" data-cy="detailSidebarSave" @click="save">
				{{ t('tables', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcCheckboxRadioSwitch, NcDialog, NcSelect } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { showError } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import ArrowDown from 'vue-material-design-icons/ArrowDown.vue'
import ArrowUp from 'vue-material-design-icons/ArrowUp.vue'

import { SIDEBAR_TABS } from './DetailRowSidebar.vue'

/**
 * The dialog in which a manager of an application chooses the sidebar tabs of a detail
 * page: which show, in which order, and which relation columns the relations tab reads.
 */
export default {
	name: 'DetailSidebarEditor',

	components: { ArrowDown, ArrowUp, NcButton, NcCheckboxRadioSwitch, NcDialog, NcSelect },

	props: {
		contextId: { type: Number, required: true },
		pageId: { type: Number, required: true },
		sidebar: { type: Array, default: null },
		columns: { type: Array, default: () => [] },
	},

	emits: ['close', 'saved'],

	data() {
		// Only the tabs the detail page has; a stored setting may name others
		const listed = (Array.isArray(this.sidebar) ? this.sidebar : []).filter(tab => SIDEBAR_TABS.includes(tab.tab))
		const names = [...listed.map(tab => tab.tab), ...SIDEBAR_TABS.filter(name => !listed.some(tab => tab.tab === name))]
		return {
			saving: false,
			tabs: names.map(name => {
				const setting = listed.find(tab => tab.tab === name)
				return {
					tab: name,
					visible: setting?.visible ?? true,
					columns: this.columns.filter(column => (setting?.columnIds ?? []).includes(column.id)),
				}
			}),
		}
	},

	computed: {
		relationColumns() {
			return this.columns.filter(column => column.type === 'relation')
		},
	},

	methods: {
		t,
		tabName(name) {
			return { relations: t('tables', 'Related rows'), activity: t('tables', 'Activity') }[name] ?? name
		},
		/**
		 * The dialog's Escape key ignores key presses in an input, so a switch with focus closes it here.
		 *
		 * @param {KeyboardEvent} event the key that was pressed
		 */
		closeFromSwitch(event) {
			if (event.target?.type === 'checkbox') {
				this.$emit('close')
			}
		},
		move(index, step) {
			const tabs = [...this.tabs]
			const [tab] = tabs.splice(index, 1)
			tabs.splice(index + step, 0, tab)
			this.tabs = tabs
		},
		async save() {
			this.saving = true
			try {
				const url = generateOcsUrl('/apps/tables/api/2/applications/{contextId}/pages/{pageId}/sidebar', { contextId: this.contextId, pageId: this.pageId })
				const tabs = this.tabs.map(tab => ({ tab: tab.tab, visible: tab.visible, columnIds: tab.columns.map(column => column.id) }))
				const saved = (await axios.put(url, { tabs })).data.ocs.data
				this.$emit('saved', saved)
				this.$emit('close')
			} catch (e) {
				showError(t('tables', 'The sidebar could not be saved'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.sidebar-editor__tabs {
	list-style: none;
	padding: 0;
}

.sidebar-editor__tab {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}

.sidebar-editor__columns {
	flex: 1 1 200px;
	min-width: 0;
}

.sidebar-editor__move {
	display: flex;
	margin-inline-start: auto;
}

/* On a narrow screen the column picker takes its own line under the tab, so the move buttons stay beside the tab name. */
@media (max-width: 512px) {
	.sidebar-editor__columns {
		order: 1;
		flex-basis: 100%;
	}
}
</style>
