<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-tags-card" data-cy="rowTagsCard">
		<NcLoadingIcon v-if="loading" :size="32" />
		<template v-else>
			<ul v-if="tags.length > 0" class="row-tags-card__tags" :aria-label="t('tables', 'Tags')">
				<li v-for="tag in tags" :key="tag.id">
					<NcChip :text="tag.name"
						:no-close="!editable"
						data-cy="rowTagsCardTag"
						@close="remove(tag)" />
				</li>
			</ul>
			<p v-else class="row-tags-card__none">
				{{ t('tables', 'No tags') }}
			</p>
			<NcSelect v-if="editable && addable.length > 0"
				v-model="picked"
				class="row-tags-card__add"
				:options="addable"
				label="name"
				:input-label="t('tables', 'Add a tag')"
				data-cy="rowTagsCardAdd"
				@update:model-value="add" />
			<p v-if="error" class="row-tags-card__error" role="alert">
				{{ error }}
			</p>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { NcChip, NcLoadingIcon, NcSelect } from '@nextcloud/vue'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'

/**
 * The Nextcloud system tags on one row. Readers see them; whoever may edit the row adds a tag
 * they may assign and removes one with its chip. The server checks both again.
 */
export default {
	name: 'RowTagsCard',
	components: {
		NcChip,
		NcLoadingIcon,
		NcSelect,
	},
	props: {
		tableId: {
			type: Number,
			required: true,
		},
		rowId: {
			type: Number,
			required: true,
		},
		// Whether the user may edit the row, and so its tags
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			loading: false,
			tags: [],
			assignable: [],
			picked: null,
			error: '',
		}
	},
	computed: {
		tagsUrl() {
			return generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/tags', { tableId: this.tableId, rowId: this.rowId })
		},
		addable() {
			const present = new Set(this.tags.map(tag => tag.id))
			return this.assignable.filter(tag => !present.has(tag.id))
		},
	},
	watch: {
		tagsUrl: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		/**
		 * Reads the tags of the row and, for an editor, the tags they may assign.
		 */
		async load() {
			const url = this.tagsUrl
			this.loading = true
			this.error = ''
			try {
				const [tags, assignable] = await Promise.all([
					axios.get(url),
					this.editable ? axios.get(generateOcsUrl('/apps/tables/api/2/tags')) : null,
				])
				if (url === this.tagsUrl) {
					this.tags = tags.data.ocs.data
					this.assignable = assignable?.data.ocs.data.tags ?? []
				}
			} catch {
				this.error = t('tables', 'The tags of this row could not be loaded')
			} finally {
				this.loading = false
			}
		},
		/**
		 * @param {{id: number, name: string}|null} tag the tag to put on the row
		 */
		async add(tag) {
			this.picked = null
			if (tag) {
				await this.change('put', tag)
			}
		},
		/**
		 * @param {{id: number, name: string}} tag the tag to take off the row
		 */
		async remove(tag) {
			await this.change('delete', tag)
		},
		/**
		 * @param {'put'|'delete'} method put to add the tag, delete to remove it
		 * @param {{id: number, name: string}} tag the tag
		 */
		async change(method, tag) {
			this.error = ''
			try {
				const response = await axios[method](this.tagsUrl + '/' + tag.id)
				this.tags = response.data.ocs.data
			} catch (e) {
				this.error = e?.response?.status === 403
					? t('tables', 'You may not change the tags of this row')
					: t('tables', 'The tag could not be changed')
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-tags-card {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));

	&__tags {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__none {
		color: var(--color-text-maxcontrast);
	}

	&__add {
		max-width: 100%;
	}

	&__error {
		color: var(--color-text-error, var(--color-error));
	}
}
</style>
