<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-notes-card" data-cy="rowNotesCard">
		<NcLoadingIcon v-if="loading" :size="32" />
		<template v-else>
			<form v-if="editable" class="row-notes-card__form" @submit.prevent="add">
				<NcTextArea v-model="draft"
					:label="t('tables', 'Add a note')"
					resize="vertical"
					data-cy="rowNotesCardInput" />
				<NcButton type="submit"
					variant="primary"
					:disabled="draft.trim() === '' || saving"
					data-cy="rowNotesCardSubmit">
					{{ t('tables', 'Add note') }}
				</NcButton>
			</form>
			<ul v-if="notes.length > 0" class="row-notes-card__list" :aria-label="t('tables', 'Notes')">
				<li v-for="note in notes" :key="note.id" class="row-notes-card__note" data-cy="rowNotesCardNote">
					<div class="row-notes-card__meta">
						<strong>{{ note.actorDisplayName }}</strong>
						<NcDateTime :timestamp="Date.parse(note.createdAt)" />
						<NcButton v-if="note.mine"
							variant="tertiary"
							:aria-label="t('tables', 'Delete note')"
							data-cy="rowNotesCardDelete"
							@click="remove(note)">
							{{ t('tables', 'Delete') }}
						</NcButton>
					</div>
					<p class="row-notes-card__message">
						{{ note.message }}
					</p>
				</li>
			</ul>
			<p v-else class="row-notes-card__none">
				{{ t('tables', 'No notes') }}
			</p>
			<NcButton v-if="notes.length < total"
				variant="secondary"
				data-cy="rowNotesCardHistory"
				@click="loadMore">
				{{ t('tables', 'Show earlier notes') }}
			</NcButton>
			<p v-if="error" class="row-notes-card__error" role="alert">
				{{ error }}
			</p>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { NcButton, NcDateTime, NcLoadingIcon, NcTextArea } from '@nextcloud/vue'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'

const PAGE_SIZE = 5

/**
 * The notes of one row, newest first, five at a time; "Show earlier notes" reads the history.
 * Whoever may edit the row adds a note, and an author deletes their own. The server checks both again.
 */
export default {
	name: 'RowNotesCard',
	components: {
		NcButton,
		NcDateTime,
		NcLoadingIcon,
		NcTextArea,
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
		// Whether the user may edit the row, and so add notes
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			loading: false,
			saving: false,
			notes: [],
			total: 0,
			draft: '',
			error: '',
		}
	},
	computed: {
		notesUrl() {
			return generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/notes', { tableId: this.tableId, rowId: this.rowId })
		},
	},
	watch: {
		notesUrl: {
			immediate: true,
			async handler() {
				this.loading = true
				this.notes = []
				await this.read(0)
				this.loading = false
			},
		},
	},
	methods: {
		t,
		/**
		 * Reads a page of notes and appends it to the list.
		 *
		 * @param {number} offset notes to skip
		 */
		async read(offset) {
			const url = this.notesUrl
			this.error = ''
			try {
				const response = await axios.get(url, { params: { limit: PAGE_SIZE, offset } })
				if (url === this.notesUrl) {
					this.notes = [...this.notes, ...response.data.ocs.data.notes]
					this.total = response.data.ocs.data.total
				}
			} catch {
				this.error = t('tables', 'The notes of this row could not be loaded')
			}
		},
		async loadMore() {
			await this.read(this.notes.length)
		},
		async add() {
			this.saving = true
			this.error = ''
			try {
				const response = await axios.post(this.notesUrl, { message: this.draft })
				this.notes = [response.data.ocs.data, ...this.notes]
				this.total += 1
				this.draft = ''
			} catch (e) {
				this.error = e?.response?.status === 403
					? t('tables', 'You may not add notes to this row')
					: t('tables', 'The note could not be added')
			} finally {
				this.saving = false
			}
		},
		/**
		 * @param {{id: number}} note the note to delete
		 */
		async remove(note) {
			this.error = ''
			try {
				await axios.delete(this.notesUrl + '/' + note.id)
				this.notes = this.notes.filter(other => other.id !== note.id)
				this.total -= 1
			} catch {
				this.error = t('tables', 'The note could not be deleted')
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-notes-card {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));

	&__form {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: var(--default-grid-baseline);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: calc(2 * var(--default-grid-baseline));
		margin: 0;
		padding: 0;
		list-style: none;
	}

	&__meta {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--default-grid-baseline);
		color: var(--color-text-maxcontrast);
	}

	&__message {
		margin: 0;
		overflow-wrap: anywhere;
		white-space: pre-wrap;
	}

	&__none {
		color: var(--color-text-maxcontrast);
	}

	&__error {
		color: var(--color-text-error, var(--color-error));
	}
}
</style>
