<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description" :loading="loading">
		<NcSelect v-model="selected"
			class="contact-select"
			:options="options"
			:clearable="true"
			:filterable="false"
			label="displayName"
			track-by="uid"
			:loading="loading"
			:disabled="column.viewColumnInformation?.readonly"
			:placeholder="t('tables', 'Search your contacts')"
			:aria-label-combobox="column.title"
			@search="onSearch">
			<template #option="item">
				<span class="contact-option">
					<span class="contact-option__title">{{ item.displayName || t('tables', 'No name') }}</span>
					<span class="contact-option__meta">{{ meta(item) }}</span>
				</span>
			</template>
			<template #selected-option="item">
				<span class="contact-option contact-option--inline">
					<span class="contact-option__title">{{ item.available === false ? t('tables', 'No access') : (item.displayName || t('tables', 'No name')) }}</span>
					<span class="contact-option__meta">{{ meta(item) }}</span>
				</span>
			</template>
			<template #no-options>
				{{ t('tables', 'No contacts found') }}
			</template>
		</NcSelect>
	</RowFormWrapper>
</template>

<script>
import { NcSelect } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import debounce from 'debounce'
import RowFormWrapper from './RowFormWrapper.vue'
import rowHelper from '../../../../components/ncTable/mixins/rowHelper.js'
import displayError from '../../../../utils/displayError.js'
import { contactDetails, fetchContact, searchContacts } from '../../../../utils/contacts.js'
import { uidOf } from '../../../../utils/uidCell.js'

export default {
	name: 'TextContactForm',

	components: {
		NcSelect,
		RowFormWrapper,
	},

	mixins: [rowHelper],

	props: {
		column: {
			type: Object,
			default: null,
		},
		// the UID, or the item as the cell reads it
		value: {
			type: [String, Object],
			default: null,
		},
	},

	emits: ['update:value'],

	data() {
		return {
			options: [],
			current: null,
			loading: false,
		}
	},

	computed: {
		selected: {
			get() {
				return this.current
			},
			set(item) {
				this.current = item ?? null
				this.$emit('update:value', item?.uid ?? '')
			},
		},
	},

	watch: {
		value: {
			immediate: true,
			async handler(value) {
				const uid = uidOf(value)
				if (!uid) {
					this.current = null
					return
				}
				if (typeof value === 'object') {
					this.current = value
					return
				}
				if (this.current?.uid !== uid) {
					const item = await fetchContact(uid)
					if (uidOf(this.value) === uid) {
						this.current = item
					}
				}
			},
		},
	},

	created() {
		this.debouncedSearch = debounce(this.search, 300)
	},

	methods: {
		t,
		meta(item) {
			return contactDetails(item)
		},
		onSearch(term) {
			this.loading = true
			this.debouncedSearch(term)
		},
		async search(term) {
			try {
				this.options = await searchContacts(term)
			} catch (e) {
				displayError(e, t('tables', 'Could not search your contacts.'))
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.contact-select {
	width: 100%;
}

.contact-option {
	display: flex;
	flex-direction: column;
	min-width: 0;
}

.contact-option__title,
.contact-option__meta {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.contact-option--inline {
	flex-direction: row;
	flex-wrap: wrap;
	align-items: baseline;
	column-gap: 8px;

	.contact-option__title {
		flex: 1 1 auto;
		min-width: 8em;
	}
}

.contact-option__meta {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}
</style>
