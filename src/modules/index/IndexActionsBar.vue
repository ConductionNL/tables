<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-actions-bar" data-cy="indexActionsBar">
		<span class="index-actions-bar__count" data-cy="indexRowCount">
			{{ t('tables', 'Rows') }}
			<NcCounterBubble :count="figures.total" />
			<span v-if="figures.partial" class="index-actions-bar__shown">
				{{ t('tables', '{shown} shown', { shown: figures.shown }) }}
			</span>
		</span>
		<div class="index-actions-bar__actions">
			<slot />
		</div>
	</div>
</template>

<script>
import { NcCounterBubble } from '@nextcloud/vue'
import { rowCount } from './indexActionsBar.js'

/**
 * The bar above a list: how many rows there are, and a slot for the buttons of the list.
 */
export default {
	name: 'IndexActionsBar',
	components: { NcCounterBubble },
	props: {
		total: {
			type: Number,
			default: undefined,
		},
		shown: {
			type: Number,
			required: true,
		},
	},
	computed: {
		figures() {
			return rowCount(this.total, this.shown)
		},
	},
}
</script>

<style lang="scss" scoped>
.index-actions-bar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline) * 2);

	&__count {
		display: inline-flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		font-weight: bold;
	}

	&__shown {
		font-weight: normal;
		color: var(--color-text-maxcontrast);
	}

	&__actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}
}
</style>
