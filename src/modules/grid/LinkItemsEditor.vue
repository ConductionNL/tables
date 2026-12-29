<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="link-items-editor" data-cy="linkItemsEditor">
		<legend class="link-items-editor__legend">
			{{ label }}<span v-if="required" aria-hidden="true"> *</span>
		</legend>
		<ol v-if="modelValue.length > 0" class="link-items-editor__list">
			<li v-for="(item, index) in modelValue"
				:key="index"
				class="link-items-editor__item"
				data-cy="linkItemsEditorItem">
				<NcTextField :model-value="item.label"
					:label="t('tables', 'Label of link {number}', { number: index + 1 })"
					:required="true"
					@update:model-value="text => change(index, { label: text })" />
				<NcTextField v-if="withIcon"
					:model-value="item.icon ?? ''"
					:label="t('tables', 'Icon of link {number}', { number: index + 1 })"
					:helper-text="t('tables', 'The name of an icon, for example account')"
					@update:model-value="icon => change(index, { icon })" />
				<LinkEditor :model-value="item.link"
					:label="t('tables', 'Link {number} opens', { number: index + 1 })"
					:required="true"
					@update:model-value="link => change(index, { link })" />
				<NcButton variant="tertiary"
					:aria-label="t('tables', 'Remove link {number}', { number: index + 1 })"
					data-cy="linkItemsEditorRemove"
					@click="remove(index)">
					<template #icon>
						<TrashCanOutline :size="20" />
					</template>
				</NcButton>
			</li>
		</ol>
		<NcButton :disabled="modelValue.length >= maxItems"
			data-cy="linkItemsEditorAdd"
			@click="add">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('tables', 'Add link') }}
		</NcButton>
	</fieldset>
</template>

<script>
import { NcButton, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import Plus from 'vue-material-design-icons/Plus.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import LinkEditor from './LinkEditor.vue'

/**
 * Edits a list of link items, each a label, a link target and, with `withIcon`, the
 * name of an icon.
 */
export default {
	name: 'LinkItemsEditor',
	components: { LinkEditor, NcButton, NcTextField, Plus, TrashCanOutline },
	props: {
		modelValue: {
			type: Array,
			default: () => [],
		},
		label: {
			type: String,
			required: true,
		},
		required: {
			type: Boolean,
			default: false,
		},
		maxItems: {
			type: Number,
			default: 50,
		},
		withIcon: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['update:modelValue'],
	methods: {
		t,
		/**
		 * @param {number} index position of the item
		 * @param {object} part the changed label or link
		 */
		change(index, part) {
			this.$emit('update:modelValue', this.modelValue.map((item, at) => at === index ? { ...item, ...part } : item))
		},
		/**
		 * @param {number} index position of the item
		 */
		remove(index) {
			this.$emit('update:modelValue', this.modelValue.filter((_, at) => at !== index))
		},
		add() {
			const item = { label: '', link: { kind: 'page', target: '' } }
			this.$emit('update:modelValue', [...this.modelValue, this.withIcon ? { ...item, icon: '' } : item])
		},
	},
}
</script>

<style lang="scss" scoped>
.link-items-editor {
	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		padding: 0;
		list-style: none;
	}

	&__item {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
	}
}
</style>
