<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<fieldset class="link-editor">
		<legend class="link-editor__legend">
			{{ label }}
		</legend>
		<p v-if="modelValue?.broken" class="link-editor__broken" data-cy="linkEditorBroken">
			{{ brokenLinkText() }}
		</p>
		<NcSelect class="link-editor__input"
			:model-value="kindOption"
			:input-label="t('tables', 'Opens a')"
			:options="kinds"
			:clearable="false"
			:required="required"
			label="label"
			@update:model-value="option => changeKind(option?.value ?? 'page')" />
		<NcTextField v-if="kind === 'url'"
			class="link-editor__input"
			:model-value="modelValue?.target ?? ''"
			:label="targetLabel"
			type="url"
			:required="required"
			@update:model-value="target => update({ target })" />
		<NcSelect v-else
			class="link-editor__input"
			:model-value="targetOption"
			:input-label="targetLabel"
			:options="targetOptions"
			:required="required"
			label="label"
			@update:model-value="option => update({ target: option?.value ?? '' })" />
	</fieldset>
</template>

<script>
import { NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapState } from 'pinia'
import { useTablesStore } from '../../store/store.js'
import { brokenLinkText } from './linkTarget.js'

/**
 * Edits a link target: the kind (page, table or view, or URL) and a page of the
 * application, a table or a view the manager picks, or the URL. A link whose target is
 * gone says so until another target is chosen.
 */
export default {
	name: 'LinkEditor',
	components: { NcSelect, NcTextField },
	props: {
		modelValue: {
			type: Object,
			default: null,
		},
		label: {
			type: String,
			required: true,
		},
		required: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['update:modelValue'],
	computed: {
		...mapState(useTablesStore, ['getContext', 'tables', 'views', 'activeContextId']),
		kinds() {
			return [
				{ value: 'page', label: t('tables', 'Page') },
				{ value: 'table', label: t('tables', 'Table') },
				{ value: 'view', label: t('tables', 'View') },
				{ value: 'url', label: t('tables', 'Web address') },
			]
		},
		kind() {
			return this.modelValue?.kind ?? 'page'
		},
		kindOption() {
			return this.kinds.find(option => option.value === this.kind)
		},
		targetLabel() {
			return {
				page: t('tables', 'Page'),
				table: t('tables', 'Table'),
				view: t('tables', 'View'),
				url: t('tables', 'Web address'),
			}[this.kind]
		},
		// The pages of the application by slug, or the tables or views the manager has by id
		targetOptions() {
			if (this.kind === 'page') {
				return Object.values(this.getContext(this.activeContextId)?.pages ?? {})
					.filter(page => page.slug)
					.map(page => ({ value: page.slug, label: page.title || page.slug }))
			}
			return (this.kind === 'table' ? this.tables : this.views)
				.map(node => ({ value: String(node.id), label: [node.emoji, node.title].filter(Boolean).join(' ') }))
		},
		// A stored target that is not among the options keeps showing as it is
		targetOption() {
			const target = this.modelValue?.target
			if (target === undefined || target === null || target === '') {
				return null
			}
			return this.targetOptions.find(option => option.value === String(target)) ?? { value: String(target), label: String(target) }
		},
	},
	methods: {
		t,
		brokenLinkText,
		/**
		 * @param {string} kind the new kind; another kind starts without a target
		 */
		changeKind(kind) {
			if (kind === this.kind) {
				return
			}
			this.$emit('update:modelValue', { kind, target: '' })
		},
		/**
		 * @param {object} change the changed part of the link
		 */
		update(change) {
			this.$emit('update:modelValue', { kind: this.kind, target: this.modelValue?.target ?? '', ...change })
		},
	},
}
</script>

<style lang="scss" scoped>
.link-editor {
	&__legend {
		font-weight: bold;
	}

	&__input {
		width: 100%;
		margin-top: var(--default-grid-baseline);
	}

	&__broken {
		margin: var(--default-grid-baseline) 0 0;
		color: var(--color-text-maxcontrast);
	}
}
</style>
