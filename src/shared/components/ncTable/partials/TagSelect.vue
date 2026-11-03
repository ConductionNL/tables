<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelect v-model="selectedTags"
		:options="options"
		label="name"
		:multiple="true"
		:taggable="tagsStore.canCreate"
		:loading="loading"
		:clearable="clearable"
		:disabled="disabled"
		:tag-width="80"
		:aria-label-combobox="t('tables', 'Tags')"
		:placeholder="tagsStore.canCreate ? t('tables', 'Select or create tags') : t('tables', 'Select tags')"
		data-cy="tagSelect" />
</template>

<script>
import { NcSelect } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { useTagsStore } from '../../../../store/tags.js'
import { useDataStore } from '../../../../store/data.js'

/**
 * Picks Nextcloud system tags for a tag cell. Offers the tags the user may assign, keeps the tags
 * the cell already has, and creates a typed tag when the administrator allows users to.
 */
export default {
	name: 'TagSelect',

	components: {
		NcSelect,
	},

	props: {
		/** tags as cells read them, [{id, name}] */
		modelValue: {
			type: Array,
			default: () => [],
		},
		clearable: {
			type: Boolean,
			default: true,
		},
		disabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:modelValue'],

	setup() {
		return { tagsStore: useTagsStore() }
	},

	data() {
		return {
			loading: true,
		}
	},

	computed: {
		options() {
			const selectedIds = this.modelValue.map(tag => tag.id)
			const assignable = this.tagsStore.tags.filter(tag => !selectedIds.includes(tag.id))
			return [...this.modelValue, ...assignable]
		},
		selectedTags: {
			get() {
				return this.modelValue
			},
			async set(tags) {
				const resolved = await Promise.all((tags ?? []).map(tag => tag.id ? tag : this.tagsStore.create(tag.name)))
				const unique = resolved.filter((tag, index) => tag && resolved.findIndex(other => other?.id === tag.id) === index)
				this.$emit('update:modelValue', unique.map(tag => ({ id: tag.id, name: tag.name })))
			},
		},
	},

	async mounted() {
		// public share pages cannot list tags; they offer the tags the cell already has
		if (!useDataStore().publicToken) {
			await this.tagsStore.load()
		}
		this.loading = false
	},

	methods: {
		t,
	},
}
</script>
