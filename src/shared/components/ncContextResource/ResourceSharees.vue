<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div class="row space-B">
			<div class="col-4">
				{{ t('tables', 'Share with accounts') }}
			</div>
			<NcSelect v-model="preExistingSharees" style="width: 100%;" :loading="loading" :options="options"
				:placeholder="getPlaceholder()"
				:searchable="true" :get-option-key="(option) => option.key"
				label="displayName"
				:aria-label-combobox="getPlaceholder()" :user-select="true"
				:close-on-select="false"
				:multiple="true"
				@search="asyncFind" @update:model-value="addShare">
				<template #noResult>
					{{ noResultText }}
				</template>
			</NcSelect>
		</div>
		<ul v-if="localSharees.length > 0" class="sharee-rights" data-cy="contextShareeRights">
			<li v-for="sharee in localSharees" :key="sharee.key" class="sharee-rights__row">
				<NcSelect :model-value="rightsOption(sharee.rights)"
					class="sharee-rights__select"
					:options="rightsOptions"
					:clearable="false"
					:searchable="false"
					label="label"
					:input-label="t('tables', 'Rights of {name}', { name: sharee.displayName })"
					@update:model-value="option => setRights(sharee, option.id)" />
			</li>
		</ul>
	</div>
</template>

<script>
import { NcSelect } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { NO_RIGHTS, SHARE_RIGHTS } from '../../utils/shareRights.js'
import formatting from '../../../shared/mixins/formatting.js'
import searchUserGroup from '../../../shared/mixins/searchUserGroup.js'
import '@nextcloud/dialogs/style.css'

export default {

	components: {
		NcSelect,
	},

	mixins: [formatting, searchUserGroup],

	props: {
		receivers: {
			type: Array,
			default: () => ([]),
		},
		selectUsers: {
			type: Boolean,
			default: true,
		},
		selectGroups: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update',
	],
	data() {
		return {
			preExistingSharees: [...this.receivers],
			localSharees: this.receivers.map(obj => ({
				id: obj.id,
				displayName: obj.displayName,
				icon: obj.icon,
				isUser: obj.isUser,
				key: obj.key,
				rights: obj.rights ?? 'full',
			})),
		}
	},

	computed: {
		rightsOptions() {
			const labels = {
				[NO_RIGHTS]: t('tables', 'No access'),
				read: t('tables', 'Read only'),
				edit: t('tables', 'Read and edit rows'),
				full: t('tables', 'Read, edit and delete rows'),
			}
			// No access is shown only for a share that has it, as the share API can create one
			const levels = this.localSharees.some(sharee => sharee.rights === NO_RIGHTS) ? [NO_RIGHTS, ...SHARE_RIGHTS] : SHARE_RIGHTS
			return levels.map(id => ({ id, label: labels[id] }))
		},

		localValue: {
			get() {
				return this.localSharees
			},
			set(v) {
				this.localSharees = v.map(obj => ({
					id: obj.id,
					displayName: obj.displayName,
					icon: obj.icon,
					isUser: obj.isUser,
					key: obj.key,
					rights: obj.rights ?? this.localSharees.find(known => known.key === obj.key)?.rights ?? 'full',
				}))
				this.$emit('update', this.localSharees)
			},
		},
	},

	methods: {
		rightsOption(rights) {
			return this.rightsOptions.find(option => option.id === rights)
		},

		setRights(sharee, rights) {
			this.localValue = this.localSharees.map(known => known.key === sharee.key ? { ...known, rights } : known)
		},

		addShare(selectedItem) {
			// the selection still carries the rights each sharee had when the dialog opened
			this.localValue = selectedItem.map(item => ({
				...item,
				rights: this.localSharees.find(known => known.key === item.key)?.rights ?? item.rights,
			}))
		},

		filterOutUnwantedItems(items) {
			// Filter out existing items
			const filteredItems = []
			items.forEach((item) => {
				const alreadyExists = this.localSharees.find((localItem) => item.id === localItem.id && item.isUser === localItem.isUser)
				if (!alreadyExists) {
					filteredItems.push(item)
				}
			})
			// Filter out current user
			return filteredItems.filter((item) => !(item.isUser && item.id === this.currentUserId))
		},

		formatResult(autocompleteResult) {
			return {
				id: autocompleteResult.id,
				displayName: autocompleteResult.label,
				icon: autocompleteResult.icon,
				isUser: autocompleteResult.source.startsWith('users'),
				key: autocompleteResult.source + '-' + autocompleteResult.id,
			}
		},

	},
}
</script>

<style lang="scss" scoped>
.sharee-rights {
	margin-block: 8px 12px;

	&__row {
		padding-block: 4px;
	}

	&__select {
		width: 100%;
	}
}

.multiselect {
	width: 100% !important;
	max-width: 100% !important;
}
</style>
