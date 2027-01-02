<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelect v-model="combinedTypeObject"
		class="columnTypeSelection"
		:options="typeOptions"
		:clearable="false"
		:aria-label-combobox="t('tables', 'Column type')"
		style="width: 100%">
		<template #option="props">
			<div class="icon-label-container">
				<TextLongIcon v-if="props.id === 'text'" />
				<LinkIcon v-if="props.id === 'text-link'" />
				<ContactIcon v-if="props.id === 'text-contact'" />
				<CalendarIcon v-if="props.id === 'text-calendar'" />
				<CounterIcon v-if="props.id === 'number'" />
				<StarIcon v-if="props.id === 'number-stars'" />
				<ProgressIcon v-if="props.id === 'number-progress'" />
				<SelectionIcon v-if="props.id === 'selection'" />
				<DatetimeIcon v-if="props.id === 'datetime'" />
				<ContactsIcon v-if="props.id === 'usergroup'" />
				<RelationIcon v-if="props.id === 'relation'" />
				<TagIcon v-if="props.id === 'tag'" />
				<JsonIcon v-if="props.id === 'json'" />
				<FileIcon v-if="props.id === 'file'" />
				<div class="multiSelectOptionLabel">
					{{ props.label }}
				</div>
			</div>
		</template>
		<template #selected-option="props">
			<TextLongIcon v-if="props.id === 'text'" />
			<LinkIcon v-if="props.id === 'text-link'" />
			<ContactIcon v-if="props.id === 'text-contact'" />
			<CalendarIcon v-if="props.id === 'text-calendar'" />
			<CounterIcon v-if="props.id === 'number'" />
			<StarIcon v-if="props.id === 'number-stars'" />
			<ProgressIcon v-if="props.id === 'number-progress'" />
			<SelectionIcon v-if="props.id === 'selection'" />
			<DatetimeIcon v-if="props.id === 'datetime'" />
			<ContactsIcon v-if="props.id === 'usergroup'" />
			<RelationIcon v-if="props.id === 'relation'" />
			<TagIcon v-if="props.id === 'tag'" />
			<JsonIcon v-if="props.id === 'json'" />
			<FileIcon v-if="props.id === 'file'" />
			<div class="multiSelectOptionLabel">
				{{ props.label }}
			</div>
		</template>
	</NcSelect>
</template>

<script>
import '@nextcloud/dialogs/style.css'
import TextLongIcon from 'vue-material-design-icons/TextLong.vue'
import LinkIcon from 'vue-material-design-icons/Link.vue'
import ContactIcon from 'vue-material-design-icons/CardAccountDetailsOutline.vue'
import CalendarIcon from 'vue-material-design-icons/CalendarOutline.vue'
import CounterIcon from 'vue-material-design-icons/Counter.vue'
import StarIcon from 'vue-material-design-icons/StarOutline.vue'
import ProgressIcon from 'vue-material-design-icons/ArrowRightThin.vue'
import SelectionIcon from 'vue-material-design-icons/FormSelect.vue'
import DatetimeIcon from 'vue-material-design-icons/ClipboardTextClockOutline.vue'
import ContactsIcon from 'vue-material-design-icons/ContactsOutline.vue'
import RelationIcon from 'vue-material-design-icons/LinkVariant.vue'
import TagIcon from 'vue-material-design-icons/TagOutline.vue'
import JsonIcon from 'vue-material-design-icons/CodeJson.vue'
import FileIcon from 'vue-material-design-icons/FileOutline.vue'
import { NcSelect } from '@nextcloud/vue'

export default {
	components: {
		SelectionIcon,
		DatetimeIcon,
		StarIcon,
		ProgressIcon,
		CounterIcon,
		LinkIcon,
		ContactIcon,
		CalendarIcon,
		TextLongIcon,
		NcSelect,
		ContactsIcon,
		RelationIcon,
		TagIcon,
		JsonIcon,
		FileIcon,
	},
	props: {
		columnId: {
			type: String,
			default: null,
		},
	},
	emits: [
		'update:columnId',
	],
	data() {
		return {
			type: 'text',
			subtype: 'line',
			typeOptions: [
				{ id: 'text', label: t('tables', 'Text') },
				{ id: 'text-link', label: t('tables', 'Link') },
				{ id: 'text-contact', label: t('tables', 'Contact') },
				{ id: 'text-calendar', label: t('tables', 'Calendar item') },

				{ id: 'number', label: t('tables', 'Number') },
				{ id: 'number-stars', label: t('tables', 'Stars rating') },
				{ id: 'number-progress', label: t('tables', 'Progress bar') },

				{ id: 'selection', label: t('tables', 'Selection') },

				{ id: 'datetime', label: t('tables', 'Date and time') },
				{ id: 'usergroup', label: t('tables', 'Users and groups') },
				{ id: 'relation', label: t('tables', 'Relation') },
				{ id: 'tag', label: t('tables', 'Tags') },
				{ id: 'json', label: t('tables', 'JSON') },
				{ id: 'file', label: t('tables', 'File') },
			],
		}
	},
	computed: {
		combinedType: {
			get() {
				return this.type ? this.type + ((this.subtype) ? ('-' + this.subtype) : '') : null
			},
			set(newValue) {
				if (newValue) {
					const types = newValue.split('-')
					this.type = types[0]
					this.subtype = types[1] || ''
					if (this.type === 'text' && !this.subtype) {
						// default subtype for type text
						this.subtype = 'line'
					}
					this.$emit('update:columnId', this.combinedType)
				}
			},
		},
		combinedTypeObject: {
			get() {
				const type = this.type
				let subtype = this.subtype

				if (type === 'text' && !['link', 'contact', 'calendar'].includes(subtype)) {
					subtype = null
				}

				if (type === 'selection') {
					subtype = null
				}

				if (type === 'datetime') {
					subtype = null
				}

				let id = type
				if (subtype !== null && subtype !== '') {
					id += '-' + subtype
				}

				return this.combinedType ? this.typeOptions.filter(item => item.id === id) : null
			},
			set(o) {
				if (o) this.combinedType = o.id
			},
		},
	},
	watch: {
		columnId() {
			this.combinedType = this.columnId
		},
	},
	mounted() {
		this.combinedType = this.columnId
	},
}
</script>
<style lang="scss" scoped>

.typeSelections {
	display: inline-flex;
}

.typeSelections span {
	padding-inline-end: 21px;
}

.multiSelectOptionLabel {
	padding-inline-start: calc(var(--default-grid-baseline) * 1);
}

.icon-label-container {
	display: flex;
	align-items: center;
}

</style>
