<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="list-page" data-cy="listPage">
		<div class="list-page__header">
			<div class="list-page__heading">
				<h2 class="list-page__title" data-cy="listPageTitle">
					<NamedIcon v-if="page.icon" :name="page.icon" :size="20" />
					{{ pageTitle(page) }}
				</h2>
				<p v-if="page.description" class="list-page__description">
					{{ page.description }}
				</p>
			</div>
			<NcActions v-if="canEdit" :aria-label="t('tables', 'Page actions')" data-cy="listPageActions">
				<NcActionButton :close-after-click="true" :disabled="target === null || columns.length === 0" data-cy="listPageConfigure" @click="showSettings = true">
					<template #icon>
						<FormatListChecks :size="20" />
					</template>
					{{ t('tables', 'Configure the list') }}
				</NcActionButton>
				<NcActionButton :close-after-click="true" data-cy="listPageEditDetails" @click="$emit('edit-details', page)">
					<template #icon>
						<TextBoxEditOutline :size="20" />
					</template>
					{{ t('tables', 'Edit page details') }}
				</NcActionButton>
				<NcActionButton :close-after-click="true" data-cy="listPageDelete" @click="$emit('delete', page)">
					<template #icon>
						<TrashCanOutline :size="20" />
					</template>
					{{ t('tables', 'Delete page') }}
				</NcActionButton>
			</NcActions>
		</div>
		<div v-if="quickFilterColumns.length > 0"
			class="list-page__quick-filters"
			role="search"
			:aria-label="t('tables', 'Quick filters')"
			data-cy="listPageQuickFilters">
			<NcTextField v-for="column in quickFilterColumns"
				:key="column.id"
				class="list-page__quick-filter"
				:label="column.title"
				:model-value="quickFilterValues[column.id] ?? ''"
				:show-trailing-button="!!quickFilterValues[column.id]"
				:data-cy="'listPageQuickFilter' + column.id"
				@update:model-value="value => setQuickFilter(column.id, value)"
				@trailing-button-click="setQuickFilter(column.id, '')" />
		</div>
		<DataWidget :key="sortKey"
			:target="target"
			:show-title="false"
			:sort="page.listSettings?.sort ?? []"
			:shown-columns="page.listSettings?.columns ?? []"
			:quick-filter-values="activeQuickFilterValues" />
		<ListSettingsDialog :show-modal="showSettings"
			:list-settings="page.listSettings"
			:columns="columns"
			:pending="saving"
			@close="showSettings = false"
			@submit="saveSettings" />
	</div>
</template>

<script>
import { NcActionButton, NcActions, NcTextField } from '@nextcloud/vue'
import { mapActions, mapState } from 'pinia'
import { computed } from 'vue'
import FormatListChecks from 'vue-material-design-icons/FormatListChecks.vue'
import TextBoxEditOutline from 'vue-material-design-icons/TextBoxEditOutline.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import NamedIcon from '../../shared/components/ncIconPicker/NamedIcon.vue'
import { useDataStore } from '../../store/data.js'
import { useTablesStore } from '../../store/store.js'
import ListSettingsDialog from '../modals/ListSettingsDialog.vue'
import DataWidget from './widgets/DataWidget.vue'
import { detailPageForTable, nodeTarget, pageTitle } from './gridLayout.js'

/**
 * A list page: the rows of the table or view the page is bound to, under the title of
 * the page. A row opens on the detail page of its table when the application has one.
 */
export default {
	name: 'ListPage',
	components: {
		DataWidget,
		FormatListChecks,
		ListSettingsDialog,
		NamedIcon,
		NcActionButton,
		NcActions,
		NcTextField,
		TextBoxEditOutline,
		TrashCanOutline,
	},
	provide() {
		return {
			gridHeadingLevel: computed(() => 3),
			tablesRowLink: this.rowLink,
		}
	},
	props: {
		// The application the page belongs to, as the API returns it
		context: {
			type: Object,
			required: true,
		},
		// The list page, as the API returns it
		page: {
			type: Object,
			required: true,
		},
		// Whether the user may change the page
		canEdit: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['edit-details', 'delete', 'saved'],
	data() {
		return {
			showSettings: false,
			saving: false,
			// Text typed in the quick filters, by column id; never saved
			quickFilterValues: {},
		}
	},
	computed: {
		...mapState(useTablesStore, ['views']),
		...mapState(useDataStore, ['getColumns']),
		// The table or view the page lists; null when it left the application
		target() {
			return nodeTarget(this.context.nodes?.[this.page.nodeRelId])
		},
		// Changed list settings seed the data widget again
		sortKey() {
			return JSON.stringify([this.page.listSettings?.sort ?? [], this.page.listSettings?.columns ?? []])
		},
		// The columns of the table or view, once the data widget loaded them
		columns() {
			return this.target ? this.getColumns(this.target.type === 'view', this.target.id) : []
		},
		// The columns the list offers a quick filter for, in the order of the settings
		quickFilterColumns() {
			const columns = this.columns ?? []
			return (this.page.listSettings?.quickFilters ?? [])
				.map(id => columns.find(column => column.id === id))
				.filter(column => column !== undefined)
		},
		// Typed text of the quick filters the list still offers
		activeQuickFilterValues() {
			const offered = this.quickFilterColumns.map(column => String(column.id))
			return Object.fromEntries(Object.entries(this.quickFilterValues).filter(([id]) => offered.includes(id)))
		},
	},
	methods: {
		pageTitle,
		...mapActions(useTablesStore, ['saveListSettings']),
		async saveSettings(listSettings) {
			this.saving = true
			const page = await this.saveListSettings({ contextId: this.context.id, pageId: this.page.id, listSettings })
			this.saving = false
			if (page) {
				this.showSettings = false
				this.$emit('saved', page)
			}
		},
		setQuickFilter(columnId, value) {
			this.quickFilterValues = { ...this.quickFilterValues, [columnId]: value }
		},
		rowLink({ isView, elementId, rowId }) {
			const tableId = isView ? this.views.find(view => view.id === elementId)?.tableId : elementId
			const detailPage = tableId ? detailPageForTable(this.context, tableId) : null
			if (!detailPage || !(rowId > 0) || this.page.listSettings?.opensDetail === false) {
				return null
			}
			return { name: 'contextPageRow', params: { contextId: this.context.id, pageId: detailPage.id, rowId } }
		},
	},
}
</script>

<style lang="scss" scoped>
.list-page {
	&__header {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-start;
		justify-content: space-between;
		gap: calc(4 * var(--default-grid-baseline));
		margin-bottom: calc(4 * var(--default-grid-baseline));
		padding-inline: calc(5 * var(--default-grid-baseline)) var(--default-grid-baseline);
	}

	&__title {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		margin: 0;
	}

	&__description {
		color: var(--color-text-maxcontrast);
	}

	&__quick-filters {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
		margin-bottom: calc(2 * var(--default-grid-baseline));
		padding-inline: calc(5 * var(--default-grid-baseline)) var(--default-grid-baseline);
	}

	&__quick-filter {
		flex: 1 1 calc(50 * var(--default-grid-baseline));
		max-width: calc(80 * var(--default-grid-baseline));
	}
}
</style>
