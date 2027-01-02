<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="groups-field">
		<NcSelect :model-value="selected"
			class="groups-field__select"
			:input-label="label"
			:options="options"
			:loading="loading"
			:disabled="disabled"
			:filterable="false"
			:close-on-select="false"
			:placeholder="limitedToNone ? t('tables', 'Managers only') : t('tables', 'Everyone')"
			multiple
			label="displayName"
			track-by="id"
			:aria-describedby="hintId"
			data-cy="groupsField"
			@search="search"
			@open="search('')"
			@update:model-value="update" />
		<p :id="hintId" class="groups-field__hint">
			{{ hint }}
		</p>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { NcSelect } from '@nextcloud/vue'
import debounce from 'debounce'

const SHARE_TYPE_GROUP = 1

let nextId = 0

/**
 * Picks the groups that see a menu item, page or widget. An empty list means everyone.
 * Groups are found through the sharee search, so the picker offers the groups the user
 * may share with. The value is a list of group ids.
 */
export default {
	name: 'GroupsField',
	components: {
		NcSelect,
	},
	props: {
		// Group ids
		modelValue: {
			type: Array,
			default: () => [],
		},
		label: {
			type: String,
			default: () => t('tables', 'Visible to'),
		},
		disabled: {
			type: Boolean,
			default: false,
		},
		// Shown under the field instead of the default explanation
		helperText: {
			type: String,
			default: null,
		},
		// The item was limited to groups that were all deleted, so only managers see it
		limitedToNone: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['update:modelValue'],
	data() {
		return {
			options: [],
			loading: false,
			// Display names of groups seen in a search, by id
			names: {},
			hintId: 'groups-field-hint-' + (++nextId),
		}
	},
	computed: {
		selected() {
			return this.modelValue.map(id => ({ id, displayName: this.names[id] ?? id }))
		},
		hint() {
			if (this.helperText !== null) {
				return this.helperText
			}
			if (this.limitedToNone && this.modelValue.length === 0) {
				return t('tables', 'The groups this was limited to no longer exist, so only managers of the application see it. Choose groups to show it again.')
			}
			return t('tables', 'Leave empty for everyone. Managers of the application always see it. Groups do not give access to data.')
		},
	},
	created() {
		this.debouncedFetch = debounce(this.fetch, 300)
	},
	methods: {
		t,
		search(query) {
			this.loading = true
			this.debouncedFetch(query)
		},
		async fetch(query) {
			try {
				const response = await axios.get(generateOcsUrl('apps/files_sharing/api/v1/sharees'), {
					params: { search: query, itemType: 'file', shareType: [SHARE_TYPE_GROUP], perPage: 20, lookup: false },
				})
				const data = response.data.ocs.data
				const found = [...(data.exact?.groups ?? []), ...(data.groups ?? [])]
				const options = []
				for (const group of found) {
					const id = group.value.shareWith
					if (options.some(option => option.id === id)) {
						continue
					}
					this.names = { ...this.names, [id]: group.label }
					options.push({ id, displayName: group.label })
				}
				this.options = options
			} catch (e) {
				console.error('Could not search groups', e)
				this.options = []
			} finally {
				this.loading = false
			}
		},
		update(value) {
			this.$emit('update:modelValue', (value ?? []).map(option => option.id))
		},
	},
}
</script>

<style lang="scss" scoped>
.groups-field {
	width: 100%;

	&__select {
		width: 100%;
	}

	&__hint {
		margin-top: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
	}
}
</style>
