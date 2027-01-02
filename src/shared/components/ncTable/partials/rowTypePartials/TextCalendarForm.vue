<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description" :loading="loading">
		<NcSelect v-model="selected"
			class="calendar-item-select"
			:options="options"
			:clearable="true"
			:filterable="false"
			label="title"
			track-by="uid"
			:loading="loading"
			:disabled="column.viewColumnInformation?.readonly"
			:placeholder="placeholder"
			:aria-label-combobox="column.title"
			@search="onSearch">
			<template #option="item">
				<span class="calendar-item-option">
					<span class="calendar-item-option__title">{{ item.title || t('tables', 'Untitled') }}</span>
					<span class="calendar-item-option__meta">{{ meta(item) }}</span>
				</span>
			</template>
			<template #selected-option="item">
				<span class="calendar-item-option calendar-item-option--inline">
					<span class="calendar-item-option__title">{{ item.available === false ? t('tables', 'No access') : (item.title || t('tables', 'Untitled')) }}</span>
					<span class="calendar-item-option__meta">{{ meta(item) }}</span>
				</span>
			</template>
			<template #no-options>
				{{ t('tables', 'No events or tasks found') }}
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
import { acceptedCalendarKinds, fetchCalendarItem, formatCalendarItemTime, searchCalendarItems } from '../../../../utils/calendarItems.js'
import { uidOf } from '../../../../utils/uidCell.js'

export default {
	name: 'TextCalendarForm',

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
		placeholder() {
			const kinds = acceptedCalendarKinds(this.column)
			if (kinds.length === 1) {
				return kinds[0] === 'task' ? t('tables', 'Search your tasks') : t('tables', 'Search your events')
			}
			return t('tables', 'Search your calendars')
		},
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
					const item = await fetchCalendarItem(uid)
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
			return [formatCalendarItemTime(item), item.calendar].filter(Boolean).join(' · ')
		},
		onSearch(term) {
			this.loading = true
			this.debouncedSearch(term)
		},
		async search(term) {
			try {
				this.options = await searchCalendarItems(term, acceptedCalendarKinds(this.column))
			} catch (e) {
				displayError(e, t('tables', 'Could not search your calendars.'))
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.calendar-item-select {
	width: 100%;
}

.calendar-item-option {
	display: flex;
	flex-direction: column;
	min-width: 0;
}

.calendar-item-option__title,
.calendar-item-option__meta {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.calendar-item-option--inline {
	flex-direction: row;
	flex-wrap: wrap;
	align-items: baseline;
	column-gap: 8px;

	.calendar-item-option__title {
		flex: 1 1 auto;
		min-width: 8em;
	}
}

.calendar-item-option__meta {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}
</style>
