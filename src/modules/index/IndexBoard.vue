<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="index-board" data-cy="indexBoard">
		<section v-for="stage in stages"
			:key="stage.id"
			class="index-board__stage"
			data-cy="indexBoardStage"
			:aria-label="stageLabel(stage)">
			<h3 class="index-board__stage-title">
				{{ stageLabel(stage) }}
				<NcCounterBubble :count="stage.rows.length" />
			</h3>
			<ul class="index-board__cards">
				<li v-for="(row, index) in stage.rows"
					:key="row['@self'] ? row['@self'].id : index"
					class="index-board__card"
					data-cy="indexBoardCard">
					<span class="index-board__card-title">{{ titleOf(row) }}</span>
					<NcActions v-if="canMove" :aria-label="t('tables', 'Move this card')">
						<NcActionButton v-for="target in targetsFor(stage)"
							:key="target.id"
							@click="$emit('move', { row, stageId: target.id })">
							{{ t('tables', 'Move to {stage}', { stage: stageLabel(target) }) }}
						</NcActionButton>
					</NcActions>
				</li>
			</ul>
		</section>
	</div>
</template>

<script>
import { NcActionButton, NcActions, NcCounterBubble } from '@nextcloud/vue'
import { boardStages } from './indexBoard.js'
import { relationTitle } from './indexCells.js'

/**
 * The rows of a page as a board with one stage per option of a selection column. A reader
 * without the update right gets no move menu.
 */
export default {
	name: 'IndexBoard',
	components: { NcActionButton, NcActions, NcCounterBubble },
	props: {
		column: {
			type: Object,
			required: true,
		},
		rows: {
			type: Array,
			required: true,
		},
		canMove: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['move'],
	computed: {
		stages() {
			return boardStages(this.column, this.rows)
		},
	},
	methods: {
		stageLabel(stage) {
			return stage.label ?? this.t('tables', 'No stage')
		},
		targetsFor(stage) {
			return this.stages.filter(candidate => candidate.id !== stage.id)
		},
		titleOf(row) {
			return relationTitle(row) || this.t('tables', 'Untitled')
		},
	},
}
</script>

<style lang="scss" scoped>
.index-board {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 3);
	overflow-x: auto;
	align-items: flex-start;

	&__stage {
		flex: 0 0 240px;
		min-width: 0;
	}

	&__stage-title {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
		margin-block-end: calc(var(--default-grid-baseline) * 2);
	}

	&__cards {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__card {
		display: flex;
		align-items: center;
		justify-content: space-between;
		padding: calc(var(--default-grid-baseline) * 2);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-element);
		background: var(--color-main-background);
	}

	&__card-title {
		overflow-wrap: anywhere;
	}
}
</style>
