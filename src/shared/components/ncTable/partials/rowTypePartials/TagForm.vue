<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description">
		<TagSelect v-model="localValue"
			:clearable="!column.mandatory"
			:disabled="column.viewColumnInformation?.readonly" />
	</RowFormWrapper>
</template>

<script>
import RowFormWrapper from './RowFormWrapper.vue'
import TagSelect from '../TagSelect.vue'
import rowHelper from '../../../../components/ncTable/mixins/rowHelper.js'

export default {
	name: 'TagForm',

	components: {
		RowFormWrapper,
		TagSelect,
	},

	mixins: [rowHelper],

	props: {
		column: {
			type: Object,
			default: null,
		},
		/** tags as cells read them, [{id, name}]; saved rows accept them as they are */
		value: {
			type: Array,
			default: null,
		},
	},

	emits: ['update:value'],

	computed: {
		localValue: {
			get() {
				return this.value ?? []
			},
			set(tags) {
				this.$emit('update:value', tags)
			},
		},
	},
}
</script>
