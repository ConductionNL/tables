<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelect class="column-picker"
		:model-value="selected"
		:input-label="label"
		:required="required"
		:options="columns"
		:loading="loading"
		:disabled="nodeRelId === null"
		:placeholder="nodeRelId === null ? t('tables', 'Choose a source first') : ''"
		label="title"
		data-cy="columnPicker"
		@update:model-value="column => $emit('update:modelValue', column?.id ?? null)" />
</template>

<script>
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { NcSelect } from '@nextcloud/vue'

/**
 * Picks a column of a widget's source, by id, from the columns the server lists for
 * that source.
 */
export default {
	name: 'ColumnPicker',
	components: { NcSelect },
	props: {
		contextId: { type: Number, required: true },
		nodeRelId: { type: Number, default: null },
		modelValue: { type: Number, default: null },
		label: { type: String, required: true },
		required: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	data() {
		return { columns: [], loading: false }
	},
	computed: {
		selected() {
			return this.columns.find(column => column.id === this.modelValue) ?? null
		},
	},
	watch: {
		nodeRelId: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		async load() {
			this.columns = []
			if (this.nodeRelId === null) {
				return
			}
			this.loading = true
			try {
				const url = generateOcsUrl('/apps/tables/api/2/contexts/{contextId}/widget-sources/{nodeRelId}/columns', { contextId: this.contextId, nodeRelId: this.nodeRelId })
				const response = await axios.get(url)
				this.columns = response.data.ocs.data
				if (this.modelValue !== null && !this.columns.some(column => column.id === this.modelValue)) {
					this.$emit('update:modelValue', null)
				}
			} catch (error) {
				console.error('Could not load the columns of the widget source', error)
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.column-picker {
	width: 100%;
}
</style>
