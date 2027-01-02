<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('tables', 'Who sees {title}', { title: item.displayTitle })"
		size="normal"
		is-form
		data-cy="menuItemGroups"
		@closing="$emit('close')"
		@submit="save">
		<GroupsField v-model="groups" :label="t('tables', 'Visible to')" :limited-to-none="limitedToNone" />
		<template #actions>
			<NcButton variant="primary" type="submit" :disabled="saving" data-cy="menuItemGroupsSave">
				{{ t('tables', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcDialog } from '@nextcloud/vue'
import GroupsField from '../../shared/components/ncGroupsField/GroupsField.vue'
import displayError from '../../shared/utils/displayError.js'

/**
 * The dialog in which a manager limits a menu item of an application to groups.
 */
export default {
	name: 'MenuItemGroups',
	components: { GroupsField, NcButton, NcDialog },
	props: {
		contextId: { type: Number, required: true },
		// The menu item as the menu API returns it
		item: { type: Object, required: true },
	},
	emits: ['close', 'saved'],
	data() {
		return {
			groups: [...(this.item.groups ?? [])],
			saving: false,
		}
	},
	computed: {
		limitedToNone() {
			return Array.isArray(this.item.groups) && this.item.groups.length === 0
		},
	},
	methods: {
		t,
		async save() {
			// an item whose groups were deleted stays hidden until groups are chosen
			if (this.limitedToNone && this.groups.length === 0) {
				this.$emit('close')
				return
			}
			this.saving = true
			try {
				const url = generateOcsUrl('/apps/tables/api/2/applications/{contextId}/menu/{itemId}/groups', { contextId: this.contextId, itemId: this.item.id })
				const saved = (await axios.put(url, { groups: this.groups })).data.ocs.data
				this.$emit('saved', saved)
				this.$emit('close')
			} catch (e) {
				displayError(e, t('tables', 'Could not save who sees the menu item.'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>
