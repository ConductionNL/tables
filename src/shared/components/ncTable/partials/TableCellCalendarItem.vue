<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-calendar-item">
		<template v-if="value">
			<span v-if="!item" class="icon-loading-small" :aria-label="t('tables', 'Loading')" />
			<span v-else-if="item.available" class="cell-calendar-item__item" :title="item.calendar">
				<CalendarIcon :size="16" />
				<span class="cell-calendar-item__title">{{ item.title || t('tables', 'Untitled') }}</span>
				<span class="cell-calendar-item__time">{{ time }}</span>
			</span>
			<span v-else
				class="cell-calendar-item__unavailable"
				data-cy="cellNoAccess"
				:title="t('tables', 'You have no access to this item in Calendar')">
				<LockIcon :size="16" />
				{{ t('tables', 'No access') }}
			</span>
		</template>
	</div>
</template>

<script>
import CalendarIcon from 'vue-material-design-icons/CalendarOutline.vue'
import LockIcon from 'vue-material-design-icons/LockOutline.vue'
import { translate as t } from '@nextcloud/l10n'
import { fetchCalendarItem, formatCalendarItemTime } from '../../../utils/calendarItems.js'

export default {
	name: 'TableCellCalendarItem',

	components: {
		CalendarIcon,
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
		time() {
			return formatCalendarItemTime(this.item)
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
				this.item = typeof this.value === 'object' && this.value?.uid ? this.value : await fetchCalendarItem(uid)
			},
		},
	},

	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.cell-calendar-item__item,
.cell-calendar-item__unavailable {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	min-width: 0;
}

.cell-calendar-item__title {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.cell-calendar-item__time,
.cell-calendar-item__unavailable {
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}
</style>
