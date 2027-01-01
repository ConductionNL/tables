<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar :name="t('tables', 'Filters and columns')"
		data-cy="indexSidebar"
		@close="$emit('close')">
		<NcAppSidebarTab id="index-search" :name="t('tables', 'Search')" :order="1">
			<form class="index-sidebar__form" @submit.prevent="$emit('search', term)">
				<NcTextField v-model="term"
					:label="t('tables', 'Search the rows')"
					trailing-button-icon="close"
					:show-trailing-button="term !== ''"
					@trailing-button-click="clear" />
				<NcButton type="submit" variant="primary">
					{{ t('tables', 'Search') }}
				</NcButton>
			</form>
		</NcAppSidebarTab>
		<NcAppSidebarTab id="index-columns" :name="t('tables', 'Columns')" :order="2">
			<NcCheckboxRadioSwitch v-for="column in columns"
				:key="column.key"
				:model-value="shown.includes(column.key)"
				@update:model-value="$emit('toggle', column.key)">
				{{ column.title }}
			</NcCheckboxRadioSwitch>
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script>
import { NcAppSidebar, NcAppSidebarTab, NcButton, NcCheckboxRadioSwitch, NcTextField } from '@nextcloud/vue'

/**
 * The sidebar of a list page: a search tab and a tab that chooses the columns shown.
 */
export default {
	name: 'IndexSidebar',
	components: { NcAppSidebar, NcAppSidebarTab, NcButton, NcCheckboxRadioSwitch, NcTextField },
	props: {
		columns: {
			type: Array,
			required: true,
		},
		shown: {
			type: Array,
			required: true,
		},
	},
	emits: ['close', 'search', 'toggle'],
	data() {
		return { term: '' }
	},
	methods: {
		clear() {
			this.term = ''
			this.$emit('search', '')
		},
	},
}
</script>

<style lang="scss" scoped>
.index-sidebar__form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
