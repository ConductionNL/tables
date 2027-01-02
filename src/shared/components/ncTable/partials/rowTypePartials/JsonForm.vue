<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description">
		<NcTextArea v-model="text"
			:label="column.title"
			:label-outside="true"
			:error="!isValid"
			:helper-text="isValid ? '' : t('tables', 'This is not valid JSON.')"
			:disabled="column.viewColumnInformation?.readonly"
			resize="vertical"
			rows="6"
			class="json-form__input" />
	</RowFormWrapper>
</template>

<script>
import { NcTextArea } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import RowFormWrapper from './RowFormWrapper.vue'
import rowHelper from '../../../../components/ncTable/mixins/rowHelper.js'
import JsonColumn from '../../mixins/columnsTypes/json.js'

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
		/** the cell value as JSON text; the form emits compact JSON text, null when empty, or the typed text when it is not JSON */
		value: {
			type: [Boolean, String, Object, Array, Number],
			default: null,
		},
	},

	emits: ['update:value'],

	data() {
		return {
			text: JsonColumn.toPrettyText(this.value),
			emitted: undefined,
		}
	},

	computed: {
		isValid() {
			return JsonColumn.isValidText(this.text)
		},
	},

	watch: {
		value(newValue) {
			if (this.emitted !== undefined && newValue === this.emitted) {
				return
			}
			this.text = JsonColumn.toPrettyText(newValue)
		},

		text(newText) {
			// text that is not JSON is emitted as it is, so the dialog can refuse to save it
			if (!JsonColumn.isValidText(newText)) {
				this.emitted = newText
			} else {
				this.emitted = newText.trim() === '' ? null : JsonColumn.toCompactText(newText)
			}
			this.$emit('update:value', this.emitted)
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
