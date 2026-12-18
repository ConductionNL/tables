<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="label-widget" :class="'label-widget--' + size" :style="style">
		<NamedIcon v-if="icon" class="label-widget__icon" :name="icon" :size="size === 'large' ? 28 : 20" />
		<span class="label-widget__text">{{ text }}</span>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import NamedIcon from '../../../shared/components/ncIconPicker/NamedIcon.vue'

const SIZES = ['normal', 'large']
// Start and end follow the reading direction
const TEXT_ALIGN = { start: 'flex-start', center: 'center', end: 'flex-end' }

export default {
	name: 'LabelWidget',
	components: {
		NamedIcon,
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// The widget's icon, passed only when the widget has no title that already shows it
		icon: {
			type: String,
			default: null,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		size() {
			return SIZES.includes(this.settings.size) ? this.settings.size : 'normal'
		},
		style() {
			return { justifyContent: TEXT_ALIGN[this.settings.textAlign] ?? TEXT_ALIGN.start }
		},
		text() {
			return (this.settings.text ?? '').trim() || (this.editable ? t('tables', 'Untitled label') : '')
		},
	},
}
</script>

<style lang="scss" scoped>
.label-widget {
	display: flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	height: 100%;
	padding: 0 calc(2 * var(--default-grid-baseline));
	color: var(--color-main-text);
	font-weight: bold;

	&--large {
		font-size: calc(var(--default-font-size) * 1.25);
	}

	&__icon {
		flex: 0 0 auto;
	}

	&__text {
		min-width: 0;
		overflow-wrap: anywhere;
	}
}
</style>
