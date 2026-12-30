<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-files" data-cy="rowFiles">
		<p v-if="files.length === 0" class="row-files__empty">
			{{ t('tables', 'No files') }}
		</p>
		<ul v-else>
			<li v-for="file in files"
				:key="file.key"
				class="row-files__item"
				data-cy="rowFile">
				<span v-if="file.noAccess" class="row-files__link row-files__link--no-access" data-cy="rowFileNoAccess">
					<LockIcon :size="20" />
					<span class="row-files__text">
						<span class="row-files__name">{{ file.name }}</span>
						<span class="row-files__column">{{ file.column }}</span>
					</span>
				</span>
				<a v-else :href="file.url" class="row-files__link">
					<img v-if="file.preview && !failedPreviews.includes(file.key)"
						:src="file.preview"
						alt=""
						class="row-files__preview"
						loading="lazy"
						@error="failedPreviews.push(file.key)">
					<span class="row-files__text">
						<span class="row-files__name">{{ file.name }}</span>
						<span class="row-files__column">{{ file.column }}</span>
					</span>
				</a>
			</li>
		</ul>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import LockIcon from 'vue-material-design-icons/LockOutline.vue'
import { rowFiles } from './rowValues.js'

/**
 * The files of the open row: one entry per filled file column, with a preview when the
 * server can make one, linking to the file in Files.
 */
export default {
	name: 'RowFiles',
	components: { LockIcon },
	props: {
		// the row as api/2 returns it, with data as a list of {columnId, value}
		row: {
			type: Object,
			default: null,
		},
		columns: {
			type: Array,
			default: () => [],
		},
		// the file columns the tab shows, all when empty
		columnIds: {
			type: Array,
			default: () => [],
		},
	},
	data() {
		return {
			failedPreviews: [],
		}
	},
	computed: {
		files() {
			return rowFiles(this.row, this.columns, this.columnIds)
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.row-files {
	padding: calc(2 * var(--default-grid-baseline));

	&__empty {
		color: var(--color-text-maxcontrast);
	}

	&__link {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		padding: var(--default-grid-baseline);
		border-radius: var(--border-radius-element, var(--border-radius-large));

		&:hover,
		&:focus-visible {
			background-color: var(--color-background-hover);
		}

		&--no-access {
			color: var(--color-text-maxcontrast);
		}
	}

	&__preview {
		width: 64px;
		height: 64px;
		object-fit: cover;
		border-radius: var(--border-radius);
		flex-shrink: 0;
	}

	&__text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__name {
		overflow-wrap: anywhere;
	}

	&__column {
		color: var(--color-text-maxcontrast);
	}
}
</style>
