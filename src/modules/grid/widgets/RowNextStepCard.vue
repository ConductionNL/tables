<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="steps.length > 0" class="row-next-step-card" data-cy="rowNextStepCard">
		<ul class="row-next-step-card__steps" :aria-label="t('tables', 'Next step')">
			<li v-for="(step, index) in steps" :key="index" data-cy="rowNextStepCardStep">
				{{ step }}
			</li>
		</ul>
		<NcButton v-if="hasAction"
			type="primary"
			:href="actionUrl"
			data-cy="rowNextStepCardAction">
			{{ actionLabel }}
		</NcButton>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

/**
 * What the row needs now: a short checklist and one button, both set on the page by
 * whoever edits it. It shows nothing when the checklist is empty.
 */
export default {
	name: 'RowNextStepCard',
	components: {
		NcButton,
	},
	props: {
		// One step per line
		checklist: {
			type: String,
			default: '',
		},
		actionLabel: {
			type: String,
			default: '',
		},
		actionUrl: {
			type: String,
			default: '',
		},
	},
	computed: {
		steps() {
			return this.checklist.split('\n').map(line => line.trim()).filter(line => line !== '')
		},
		hasAction() {
			return this.actionLabel.trim() !== '' && this.actionUrl !== ''
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.row-next-step-card {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(3 * var(--default-grid-baseline));

	&__steps {
		margin: 0;
		padding-inline-start: calc(5 * var(--default-grid-baseline));
		list-style: disc;
		overflow-wrap: anywhere;
	}
}
</style>
