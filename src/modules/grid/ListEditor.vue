<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="list-editor">
		<legend class="list-editor__legend">
			{{ label }}
		</legend>
		<ol v-if="modelValue.length > 0" class="list-editor__items">
			<li v-for="(item, index) in modelValue" :key="index" class="list-editor__item">
				<template v-for="field in fields">
					<NcSelect v-if="field.options"
						:key="field.key"
						class="list-editor__input"
						:model-value="field.options.find(option => option.value === item[field.key]) ?? null"
						:input-label="field.label"
						:options="field.options"
						:clearable="false"
						label="label"
						@update:model-value="option => update(index, field.key, option?.value ?? '')" />
					<NcTextField v-else
						:key="field.key"
						class="list-editor__input"
						:model-value="item[field.key] ?? ''"
						:label="field.label"
						@update:model-value="text => update(index, field.key, text)" />
				</template>
				<NcButton variant="tertiary"
					:aria-label="t('tables', 'Remove item {number}', { number: index + 1 })"
					@click="remove(index)">
					<template #icon>
						<Delete :size="20" />
					</template>
				</NcButton>
			</li>
		</ol>
		<NcButton :disabled="maxItems !== undefined && modelValue.length >= maxItems" @click="add">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ addLabel }}
		</NcButton>
	</fieldset>
</template>

<script>
import { NcButton, NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import Delete from 'vue-material-design-icons/TrashCanOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'

/**
 * Edits a list of small objects, one row of fields per item, such as the filters or the
 * numbers of a widget.
 */
export default {
	name: 'ListEditor',
	components: { NcButton, NcSelect, NcTextField, Delete, Plus },
	props: {
		modelValue: {
			type: Array,
			required: true,
		},
		label: {
			type: String,
			required: true,
		},
		addLabel: {
			type: String,
			required: true,
		},
		// {key, label, options?} per field of an item
		fields: {
			type: Array,
			required: true,
		},
		maxItems: {
			type: Number,
			default: undefined,
		},
	},
	emits: ['update:modelValue'],
	methods: {
		t,
		add() {
			const item = Object.fromEntries(this.fields.map(field => [field.key, field.options?.[0]?.value ?? '']))
			this.$emit('update:modelValue', [...this.modelValue, item])
		},
		remove(index) {
			this.$emit('update:modelValue', this.modelValue.filter((_, i) => i !== index))
		},
		update(index, key, value) {
			this.$emit('update:modelValue', this.modelValue.map((item, i) => i === index ? { ...item, [key]: value } : item))
		},
	},
}
</script>

<style lang="scss" scoped>
.list-editor {
	&__legend {
		font-weight: bold;
	}

	&__items {
		list-style: none;
		padding: 0;
		margin: 0;
	}

	&__item {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: var(--default-grid-baseline);
		margin-bottom: calc(2 * var(--default-grid-baseline));
	}

	&__input {
		flex: 1 1 10em;
		min-width: 0;
	}
}
</style>
