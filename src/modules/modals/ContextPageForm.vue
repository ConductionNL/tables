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
			</NcRadioGroup>
			<template v-if="isDetail">
				<NcSelect v-if="tableOptions.length > 0"
					:model-value="tableOption"
					:input-label="t('tables', 'Table')"
					:options="tableOptions"
					:clearable="false"
					:required="true"
					:placeholder="t('tables', 'Pick the table whose rows this page shows')"
					label="label"
					data-cy="contextPageTable"
					@update:model-value="option => nodeRelId = option?.id ?? null" />
				<NcNoteCard v-else type="info" data-cy="contextPageNoTable">
					{{ t('tables', 'Add a table to the application first.') }}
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
			<GroupsField v-if="page"
				v-model="groups"
				:label="t('tables', 'Visible to')"
				data-cy="contextPageGroups" />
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
import GroupsField from '../../shared/components/ncGroupsField/GroupsField.vue'
import IconField from '../../shared/components/ncIconPicker/IconField.vue'
import { PAGE_TYPE_DETAIL, PAGE_TYPE_GRID, applicationTableOptions, isDetailPage, isStartPage, pageSlugError } from '../grid/gridLayout.js'

/**
 * Asks for the type, title, icon, slug and description of a new page, or for the title,
 * icon, description and groups of the page being edited, whose slug and type never
 * change. A detail page also asks for the table whose rows it shows; that table can be
 * changed. A new page is visible to everyone; its groups are set once it exists.
 */
export default {
	name: 'ContextPageForm',
	components: {
		GroupsField,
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
		// The nodes of the application by relation id: the tables a detail page can show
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
			pageType: PAGE_TYPE_GRID,
			nodeRelId: null,
			title: '',
			icon: null,
			slug: '',
			description: '',
			groups: [],
		}
	},
	computed: {
		...mapState(useTablesStore, ['tables']),
		isDetail() {
			return this.page ? isDetailPage(this.page) : this.pageType === PAGE_TYPE_DETAIL
		},
		tableOptions() {
			return applicationTableOptions(this.nodes, this.tables)
		},
		tableOption() {
			return this.tableOptions.find(option => option.id === this.nodeRelId) ?? null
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
				&& (!this.isDetail || this.tableOption !== null)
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
				this.groups = [...(this.page?.groups ?? [])]
			}
		},
	},
	methods: {
		/**
		 * Hands the fields to the parent. Fields left empty are sent empty, so they are removed.
		 * A slug and a type go only with a new page; left empty, the server gives a slug.
		 * A detail page always sends its table.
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
			if (this.isDetail) {
				data.nodeRelId = this.nodeRelId
			}
			// The groups have their own route; they go along only when they changed
			const before = [...(this.page?.groups ?? [])].sort()
			const after = [...this.groups].sort()
			const groups = this.page && JSON.stringify(before) !== JSON.stringify(after) ? this.groups : undefined
			this.$emit('submit', data, groups)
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
