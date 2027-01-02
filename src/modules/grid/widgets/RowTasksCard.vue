<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-tasks-card" data-cy="rowTasksCard">
		<NcLoadingIcon v-if="loading" :size="32" />
		<p v-else-if="error" class="row-tasks-card__error" role="alert">
			{{ error }}
		</p>
		<p v-else-if="tasks.length === 0" class="row-tasks-card__none">
			{{ t('tables', 'No tasks linked') }}
		</p>
		<ul v-else class="row-tasks-card__list" :aria-label="t('tables', 'Tasks')">
			<li v-for="task in tasks"
				:key="task.linkId"
				class="row-tasks-card__task"
				:class="{ 'row-tasks-card__task--overdue': task.overdue }"
				data-cy="rowTasksCardTask">
				<a v-if="task.url" :href="task.url" class="row-tasks-card__title">{{ task.title || t('tables', 'Untitled task') }}</a>
				<span v-else class="row-tasks-card__title">{{ task.title || t('tables', 'Untitled task') }}</span>
				<span class="row-tasks-card__due" :class="{ 'row-tasks-card__due--overdue': task.overdue }">
					{{ dueText(task) }}
				</span>
			</li>
		</ul>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { NcLoadingIcon } from '@nextcloud/vue'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import moment from '@nextcloud/moment'

/**
 * The open tasks of the Tasks app that the row links to, up to five by due date, overdue ones
 * marked in words as well as colour. A task the user cannot open shows its title without a link.
 */
export default {
	name: 'RowTasksCard',
	components: {
		NcLoadingIcon,
	},
	props: {
		tableId: {
			type: Number,
			required: true,
		},
		rowId: {
			type: Number,
			required: true,
		},
	},
	data() {
		return {
			loading: false,
			tasks: [],
			error: '',
		}
	},
	computed: {
		tasksUrl() {
			return generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/tasks', { tableId: this.tableId, rowId: this.rowId })
		},
	},
	watch: {
		tasksUrl: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		/**
		 * Reads the tasks the row links to.
		 */
		async load() {
			const url = this.tasksUrl
			this.loading = true
			this.error = ''
			try {
				const response = await axios.get(url)
				if (url === this.tasksUrl) {
					this.tasks = response.data.ocs.data
				}
			} catch {
				this.error = t('tables', 'The tasks of this row could not be loaded')
			} finally {
				this.loading = false
			}
		},
		/**
		 * @param {{due: string|null, overdue: boolean}} task a task of the list
		 * @return {string} the due date, with "Overdue" in front of a late one
		 */
		dueText(task) {
			if (!task.due) {
				return t('tables', 'No due date')
			}
			const date = moment(task.due).format('LL')
			return task.overdue ? t('tables', 'Overdue since {date}', { date }) : t('tables', 'Due {date}', { date })
		},
	},
}
</script>

<style lang="scss" scoped>
.row-tasks-card {
	&__none {
		color: var(--color-text-maxcontrast);
	}

	&__error {
		color: var(--color-text-error, var(--color-error));
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__task {
		display: flex;
		flex-direction: column;
	}

	&__title {
		overflow-wrap: anywhere;
	}

	&__due {
		color: var(--color-text-maxcontrast);

		&--overdue {
			color: var(--color-text-error, var(--color-error));
			font-weight: bold;
		}
	}
}
</style>
