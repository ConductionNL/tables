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
		<DataWidget :target="target" :show-title="false" />
	</div>
</template>

<script>
import { NcActionButton, NcActions } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { computed } from 'vue'
import TextBoxEditOutline from 'vue-material-design-icons/TextBoxEditOutline.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import NamedIcon from '../../shared/components/ncIconPicker/NamedIcon.vue'
import { useTablesStore } from '../../store/store.js'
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
		NamedIcon,
		NcActionButton,
		NcActions,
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
	emits: ['edit-details', 'delete'],
	computed: {
		...mapState(useTablesStore, ['views']),
		// The table or view the page lists; null when it left the application
		target() {
			return nodeTarget(this.context.nodes?.[this.page.nodeRelId])
		},
	},
	methods: {
		pageTitle,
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
}
</style>
