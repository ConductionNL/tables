<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="page ? t('tables', 'Edit page details') : t('tables', 'Add page')"
		size="normal"
		is-form
		data-cy="contextPageForm"
		@closing="$emit('close')"
		@submit="submit">
		<div class="context-page-form">
			<NcRadioGroup v-if="!page"
				v-model="pageType"
				:label="t('tables', 'Page type')"
				data-cy="contextPageType">
				<NcRadioGroupButton :label="t('tables', 'Grid')" :value="PAGE_TYPE_GRID" data-cy="contextPageTypeGrid" />
				<NcRadioGroupButton :label="t('tables', 'Detail of one row')" :value="PAGE_TYPE_DETAIL" data-cy="contextPageTypeDetail" />
				<NcRadioGroupButton :label="t('tables', 'List of rows')" :value="PAGE_TYPE_LIST" data-cy="contextPageTypeList" />
			</NcRadioGroup>
			<template v-if="isDetail || isList">
				<NcSelect v-if="nodeOptions.length > 0"
					:model-value="nodeOption"
					:input-label="isList ? t('tables', 'Table or view') : t('tables', 'Table')"
					:options="nodeOptions"
					:clearable="false"
					:required="true"
					:placeholder="isList ? t('tables', 'Pick the table or view whose rows this page lists') : t('tables', 'Pick the table whose rows this page shows')"
					label="label"
					data-cy="contextPageTable"
					@update:model-value="option => nodeRelId = option?.id ?? null" />
				<NcNoteCard v-else type="info" data-cy="contextPageNoTable">
					{{ isList ? t('tables', 'Add a table or view to the application first.') : t('tables', 'Add a table to the application first.') }}
				</NcNoteCard>
				<NcNoteCard v-if="isList && page && nodeRelId !== page.nodeRelId" type="warning" data-cy="contextPageListRebind">
					{{ t('tables', 'The columns, sort and quick filters of this list are reset to those of the new table or view.') }}
				</NcNoteCard>
			</template>
			<NcTextField v-model="title"
				:label="t('tables', 'Title')"
				:helper-text="isStartPage ? t('tables', 'Leave empty to call it Home.') : ''"
				:maxlength="200"
				data-cy="contextPageTitle" />
			<IconField v-model="icon" :label="t('tables', 'Icon')" />
			<NcTextField v-if="page"
				:model-value="page.slug ?? ''"
				:label="t('tables', 'Slug')"
				:helper-text="t('tables', 'Used by imports and links to this page. It stays as it was set when the page was added.')"
				readonly
				data-cy="contextPageSlug" />
			<NcTextField v-else
				v-model="slug"
				:label="t('tables', 'Slug')"
				:maxlength="200"
				:error="slugError !== null"
				:aria-invalid="slugError !== null ? 'true' : undefined"
				:helper-text="slugError ?? t('tables', 'Used by imports and links to this page. It cannot be changed later. Leave empty to get one automatically.')"
				data-cy="contextPageSlug" />
			<NcTextArea v-model="description"
				:label="t('tables', 'Description')"
				:maxlength="2000"
				resize="vertical"
				rows="3"
				data-cy="contextPageDescription" />
		</div>
		<template #actions>
			<NcButton variant="primary"
				type="submit"
				:disabled="!canSubmit || pending"
				data-cy="contextPageSubmit">
				{{ page ? t('tables', 'Save') : t('tables', 'Add page') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcDialog, NcNoteCard, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextArea, NcTextField } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { useTablesStore } from '../../store/store.js'
import IconField from '../../shared/components/ncIconPicker/IconField.vue'
import { PAGE_TYPE_DETAIL, PAGE_TYPE_GRID, PAGE_TYPE_LIST, applicationNodeOptions, applicationTableOptions, isDetailPage, isListPage, isStartPage, pageSlugError } from '../grid/gridLayout.js'

/**
 * Asks for the type, title, icon, slug and description of a new page, or for the title,
 * icon and description of the page being edited, whose slug and type never change. A
 * detail page also asks for the table whose rows it shows, a list page for the table or view
 * whose rows it lists; that table or view can be changed.
 */
export default {
	name: 'ContextPageForm',
	components: {
		IconField,
		NcButton,
		NcDialog,
		NcNoteCard,
		NcRadioGroup,
		NcRadioGroupButton,
		NcSelect,
		NcTextArea,
		NcTextField,
	},
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		// The page to edit; null for a new page
		page: {
			type: Object,
			default: null,
		},
		// The nodes of the application by relation id: the tables and views a page can show
		nodes: {
			type: Object,
			default: () => ({}),
		},
		// The page is being added or saved
		pending: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['close', 'submit'],
	data() {
		return {
			PAGE_TYPE_DETAIL,
			PAGE_TYPE_GRID,
			PAGE_TYPE_LIST,
			pageType: PAGE_TYPE_GRID,
			nodeRelId: null,
			title: '',
			icon: null,
			slug: '',
			description: '',
		}
	},
	computed: {
		...mapState(useTablesStore, ['tables', 'views']),
		isDetail() {
			return this.page ? isDetailPage(this.page) : this.pageType === PAGE_TYPE_DETAIL
		},
		isList() {
			return this.page ? isListPage(this.page) : this.pageType === PAGE_TYPE_LIST
		},
		nodeOptions() {
			return this.isList ? applicationNodeOptions(this.nodes, this.tables, this.views) : applicationTableOptions(this.nodes, this.tables)
		},
		nodeOption() {
			return this.nodeOptions.find(option => option.id === this.nodeRelId) ?? null
		},
		slugError() {
			return this.page ? null : pageSlugError(this.slug.trim())
		},
		// The start page goes without a title, then it is called Home
		isStartPage() {
			return isStartPage(this.page)
		},
		canSubmit() {
			return (this.isStartPage || this.title.trim() !== '')
				&& this.slugError === null
				&& (!(this.isDetail || this.isList) || this.nodeOption !== null)
		},
	},
	watch: {
		showModal(open) {
			if (open) {
				this.pageType = PAGE_TYPE_GRID
				this.nodeRelId = this.page?.nodeRelId ?? null
				this.title = this.page?.title ?? ''
				this.icon = this.page?.icon ?? null
				this.slug = ''
				this.description = this.page?.description ?? ''
			}
		},
	},
	methods: {
		/**
		 * Hands the fields to the parent. Fields left empty are sent empty, so they are removed.
		 * A slug and a type go only with a new page; left empty, the server gives a slug.
		 * A detail or list page always sends its table or view.
		 */
		submit() {
			if (!this.canSubmit || this.pending) {
				return
			}
			const data = { title: this.title.trim(), icon: this.icon ?? '', description: this.description.trim() }
			const slug = this.slug.trim()
			if (!this.page && slug !== '') {
				data.slug = slug
			}
			if (!this.page) {
				data.pageType = this.pageType
			}
			if (this.isDetail || this.isList) {
				data.nodeRelId = this.nodeRelId
			}
			this.$emit('submit', data)
		},
	},
}
</script>

<style lang="scss" scoped>
.context-page-form {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
