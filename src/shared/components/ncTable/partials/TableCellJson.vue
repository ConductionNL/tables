<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-json" :style="{ opacity: !canEditCell() ? 0.6 : 1 }">
		<div v-if="!isEditing"
			class="cell-json__value"
			:tabindex="canEditCell() ? 0 : -1"
			:role="canEditCell() ? 'button' : null"
			:aria-label="canEditCell() ? t('tables', 'Edit JSON value') : null"
			@click="startEditing"
			@keydown.enter.prevent="startEditing"
			@keydown.space.prevent="startEditing">
			<code v-if="compactText">{{ compactText }}</code>
		</div>
		<div v-else class="cell-json__editor">
			<NcTextArea ref="input"
				v-model="safeEditValue"
				:label="t('tables', 'JSON value')"
				:error="!isValid"
				:helper-text="isValid ? '' : t('tables', 'This is not valid JSON.')"
				:disabled="localLoading || !canEditCell()"
				resize="vertical"
				rows="6"
				class="cell-json__input"
				@keydown.esc="cancelEdit"
				@keydown.enter.ctrl.exact.prevent="saveChanges"
				@keydown.enter.meta.exact.prevent="saveChanges" />
			<div class="cell-json__actions">
				<NcButton variant="tertiary" :disabled="localLoading" @click="cancelEdit">
					{{ t('tables', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="localLoading || !isValid" @click="saveChanges">
					{{ t('tables', 'Save') }}
				</NcButton>
			</div>
			<div v-if="localLoading" class="icon-loading-small icon-loading-inline" />
		</div>
	</div>
</template>

<script>
import { NcButton, NcTextArea } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import cellEditMixin from '../mixins/cellEditMixin.js'
import JsonColumn from '../mixins/columnsTypes/json.js'

export default {
	name: 'TableCellJson',

	components: {
		NcButton,
		NcTextArea,
	},

	mixins: [cellEditMixin],

	computed: {
		compactText() {
			return JsonColumn.toText(this.value)
		},

		safeEditValue: {
			get() {
				return this.editValue ?? ''
			},
			set(value) {
				this.editValue = value
			},
		},

		isValid() {
			return JsonColumn.isValidText(this.editValue)
		},
	},

	methods: {
		t,

		startEditing() {
			if (!this.canEditCell()) {
				return false
			}
			this.editValue = JsonColumn.toPrettyText(this.value)
			this.isEditing = true
			this.$nextTick(() => {
				this.$refs.input?.focus()
			})
		},

		cancelEdit() {
			this.editValue = this.value
			this.isEditing = false
		},

		async saveChanges() {
			if (this.localLoading || !this.isValid) {
				return
			}

			const text = (this.editValue ?? '').trim()
			const newValue = text === '' ? null : JsonColumn.toCompactText(text)
			if (newValue === (JsonColumn.toCompactText(JsonColumn.toText(this.value)) || null)) {
				this.isEditing = false
				return
			}

			const success = await this.updateCellValue(newValue)
			if (!success) {
				this.cancelEdit()
			}

			this.localLoading = false
			this.isEditing = false
		},
	},
}
</script>

<style scoped>
.cell-json {
	width: 100%;
}

.cell-json__value {
	min-height: 20px;
	cursor: pointer;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.cell-json__value code {
	font-family: var(--font-face-monospace, monospace);
}

.cell-json__editor {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	min-width: min(320px, 80vw);
}

.cell-json__input :deep(textarea) {
	font-family: var(--font-face-monospace, monospace);
}

.cell-json__actions {
	display: flex;
	justify-content: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
