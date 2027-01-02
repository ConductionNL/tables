<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-contact">
		<template v-if="value">
			<span v-if="!item" class="icon-loading-small" :aria-label="t('tables', 'Loading')" />
			<span v-else-if="item.available" class="cell-contact__item" :title="details">
				<AccountIcon :size="16" />
				<span class="cell-contact__title">{{ item.displayName || t('tables', 'No name') }}</span>
			</span>
			<span v-else
				class="cell-contact__unavailable"
				data-cy="cellNoAccess"
				:title="t('tables', 'You have no access to this contact in Contacts')">
				<LockIcon :size="16" />
				{{ t('tables', 'No access') }}
			</span>
		</template>
	</div>
</template>

<script>
import AccountIcon from 'vue-material-design-icons/AccountOutline.vue'
import LockIcon from 'vue-material-design-icons/LockOutline.vue'
import { translate as t } from '@nextcloud/l10n'
import { contactDetails, fetchContact } from '../../../utils/contacts.js'

export default {
	name: 'TableCellContact',

	components: {
		AccountIcon,
		LockIcon,
	},

	props: {
		column: {
			type: Object,
			default: () => {},
		},
		rowId: {
			type: Number,
			default: null,
		},
		value: {
			type: [String, Object],
			default: '',
		},
	},

	data() {
		return {
			item: null,
		}
	},

	computed: {
		uid() {
			return typeof this.value === 'object' ? this.value?.uid : this.value
		},
		details() {
			return contactDetails(this.item)
		},
	},

	watch: {
		uid: {
			immediate: true,
			async handler(uid) {
				this.item = null
				if (!uid) {
					return
				}
				this.item = typeof this.value === 'object' && this.value?.uid ? this.value : await fetchContact(uid)
			},
		},
	},

	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.cell-contact__item,
.cell-contact__unavailable {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	min-width: 0;
}

.cell-contact__title {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.cell-contact__unavailable {
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}
</style>
