<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description">
		<NcTextArea
			v-model="localValue"
			class="json-form__input"
			:label="t('tables', 'JSON value')"
			:disabled="column.viewColumnInformation?.readonly"
			:error="!isValidJson"
			:helper-text="isValidJson ? '' : t('tables', 'This is not valid JSON')"
			resize="vertical" />
	</RowFormWrapper>
</template>

<script>
import { NcTextArea } from '@nextcloud/vue'
import { t } from '@nextcloud/l10n'
import RowFormWrapper from './RowFormWrapper.vue'
import rowHelper from '../../../../components/ncTable/mixins/rowHelper.js'

export default {
	name: 'JsonForm',
	components: {
		NcTextArea,
		RowFormWrapper,
	},
	mixins: [rowHelper],
	props: {
		column: {
			type: Object,
			default: null,
		},
		value: {
			type: String,
			default: null,
		},
	},
	emits: [
		'update:value',
	],
	computed: {
		localValue: {
			get() {
				return this.value ?? ''
			},
			set(v) {
				this.$emit('update:value', v === '' ? null : v)
			},
		},
		isValidJson() {
			if (this.localValue === '') {
				return true
			}
			try {
				JSON.parse(this.localValue)
				return true
			} catch {
				return false
			}
		},
	},
	methods: {
		t,
	},
}
</script>

<style scoped>
.json-form__input :deep(textarea) {
	font-family: var(--font-face-monospace, monospace);
}
</style>
