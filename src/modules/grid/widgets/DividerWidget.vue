<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="divider-widget" :class="'divider-widget--' + lineStyle">
		<div v-if="dividerStyle === 'heading'"
			class="divider-widget__heading"
			role="separator"
			aria-orientation="horizontal"
			:aria-label="heading">
			<hr class="divider-widget__line" aria-hidden="true">
			<span v-if="heading" class="divider-widget__heading-text">{{ heading }}</span>
			<hr class="divider-widget__line" aria-hidden="true">
		</div>
		<hr v-else-if="dividerStyle === 'line'" class="divider-widget__line">
		<div v-else class="divider-widget__space" role="separator" aria-orientation="horizontal" />
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

const STYLES = ['line', 'space', 'heading']
const LINE_STYLES = ['solid', 'dashed', 'dotted']

export default {
	name: 'DividerWidget',
	props: {
		settings: {
			type: Object,
			required: true,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		dividerStyle() {
			return STYLES.includes(this.settings.style) ? this.settings.style : 'line'
		},
		lineStyle() {
			return LINE_STYLES.includes(this.settings.lineStyle) ? this.settings.lineStyle : 'solid'
		},
		heading() {
			return (this.settings.heading ?? '').trim() || (this.editable ? t('tables', 'Untitled divider') : '')
		},
	},
}
</script>

<style lang="scss" scoped>
.divider-widget {
	display: flex;
	align-items: center;
	height: 100%;
	padding: 0 calc(2 * var(--default-grid-baseline));

	&__line {
		flex: 1 1 auto;
		width: 100%;
		margin: 0;
		border: 0;
		border-top: 1px solid var(--color-border-dark);
	}

	&--dashed &__line {
		border-top-style: dashed;
	}

	&--dotted &__line {
		border-top-style: dotted;
	}

	&__heading {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		width: 100%;
		min-width: 0;
	}

	&__heading-text {
		flex: 0 1 auto;
		min-width: 0;
		overflow-wrap: anywhere;
		color: var(--color-text-maxcontrast);
		font-weight: bold;
	}

	&__space {
		width: 100%;
	}
}
</style>
