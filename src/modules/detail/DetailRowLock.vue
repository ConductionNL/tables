<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="detail-row-lock" data-cy="detailRowLock">
		<NcNoteCard v-if="lock && !lockedByMe" type="warning" data-cy="detailRowLockedByOther">
			{{ t('tables', 'Locked by {user}', { user: lock.userId }) }}
			<span class="detail-row-lock__until">{{ untilText }}</span>
		</NcNoteCard>
		<NcNoteCard v-else-if="lockedByMe" type="info" data-cy="detailRowLockedByMe">
			{{ t('tables', 'You locked this row') }}
			<span class="detail-row-lock__until">{{ untilText }}</span>
		</NcNoteCard>
		<NcButton v-if="showButtons && canUpdate && !lock"
			variant="secondary"
			:disabled="busy"
			data-cy="detailRowLockButton"
			@click="take">
			<template #icon>
				<LockOutline :size="20" />
			</template>
			{{ t('tables', 'Lock') }}
		</NcButton>
		<NcButton v-else-if="showButtons && lockedByMe"
			variant="secondary"
			:disabled="busy"
			data-cy="detailRowUnlockButton"
			@click="release">
			<template #icon>
				<LockOpenVariantOutline :size="20" />
			</template>
			{{ t('tables', 'Unlock') }}
		</NcButton>
		<NcButton v-else-if="showButtons && lock && canManage"
			variant="tertiary"
			:disabled="busy"
			:aria-label="t('tables', 'Release the lock of {user}', { user: lock.userId })"
			data-cy="detailRowBreakLockButton"
			@click="release">
			<template #icon>
				<LockOpenVariantOutline :size="20" />
			</template>
			{{ t('tables', 'Release lock') }}
		</NcButton>
	</div>
</template>

<script>
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import LockOutline from 'vue-material-design-icons/LockOutline.vue'
import LockOpenVariantOutline from 'vue-material-design-icons/LockOpenVariantOutline.vue'
import displayError from '../../shared/utils/displayError.js'
import { useEventBusSubscriptions } from '../../shared/composables/useEventBusSubscriptions.js'
import { lockNeedsRenewal } from './rowLock.js'

export const LOCK_POLL_MS = 15000
// A value of the row is being changed on the page, as in the fields widget
export const EDIT_IN_PLACE = 'tables:row:edit-in-place'

/**
 * The lock state of the row a detail page shows: who holds the lock, and a button to take or
 * release it for users who may change the row. The state is polled while the page is open.
 *
 * Opening the row for editing, in the row dialog or on a value of the page, takes the lock when nobody holds it; that lock is released again
 * when the editor closes (saved or cancelled) or the page is left. A lock taken with the button
 * stays until the button releases it. While the page is open, a lock the user holds is renewed
 * before it runs out.
 */
export default {
	name: 'DetailRowLock',

	components: {
		LockOpenVariantOutline,
		LockOutline,
		NcButton,
		NcNoteCard,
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
		canUpdate: {
			type: Boolean,
			default: false,
		},
		// Managers of the table may release a lock someone else holds
		canManage: {
			type: Boolean,
			default: false,
		},
		// False where the page offers taking and releasing the lock in a menu of its own
		showButtons: {
			type: Boolean,
			default: true,
		},
	},
	emits: ['state'],

	setup() {
		return { ...useEventBusSubscriptions() }
	},

	data() {
		return {
			lock: null,
			busy: false,
			timer: null,
			// True while the lock was taken by opening the editor, not by the button
			lockedForEdit: false,
		}
	},

	computed: {
		lockedByMe() {
			return this.lock !== null && this.lock.userId === getCurrentUser()?.uid
		},
		untilText() {
			if (!this.lock?.expiresAt) {
				return ''
			}
			const time = new Date(this.lock.expiresAt).toLocaleTimeString(undefined, { timeStyle: 'short' })
			return t('tables', 'until {time}', { time })
		},
		lockState() {
			return {
				canTake: this.canUpdate && !this.lock,
				lockedByMe: this.lockedByMe,
				canBreak: !!this.lock && !this.lockedByMe && this.canManage,
				holder: this.lock?.userId ?? '',
			}
		},
		lockUrl() {
			return generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/lock', { tableId: this.tableId, rowId: this.rowId })
		},
	},

	watch: {
		// What the buttons would offer, for a menu that offers it instead
		lockState: {
			immediate: true,
			handler(state) {
				this.$emit('state', state)
			},
		},
		rowId: {
			immediate: true,
			handler(newRowId, oldRowId) {
				if (oldRowId !== undefined) {
					this.releaseEditLock(oldRowId)
				}
				this.lock = null
				this.refresh()
			},
		},
	},

	mounted() {
		this.timer = setInterval(this.refresh, LOCK_POLL_MS)
		this.subscribeToEventBus('tables:row:edit', this.onEditStarted)
		this.subscribeToEventBus(EDIT_IN_PLACE, this.onEditStarted)
		this.subscribeToEventBus('tables:row:edit:closed', this.onEditClosed)
	},

	beforeUnmount() {
		clearInterval(this.timer)
		this.releaseEditLock(this.rowId)
	},

	methods: {
		t,
		async refresh() {
			const { tableId, rowId } = this
			try {
				const url = generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}', { tableId, rowId })
				const response = await axios.get(url)
				if (tableId !== this.tableId || rowId !== this.rowId) {
					return
				}
				this.lock = response.data.ocs.data.lock ?? null
				if (this.lockedByMe && !this.busy && lockNeedsRenewal(this.lock, Date.now(), LOCK_POLL_MS)) {
					await this.take()
				}
			} catch (e) {
				// The row header keeps its last known state; the page itself reports a missing row.
			}
		},
		async onEditStarted(rowInfo) {
			if (rowInfo?.row?.id !== this.rowId || !this.canUpdate || this.lock !== null || this.busy) {
				return
			}
			if (await this.take()) {
				this.lockedForEdit = true
			}
		},
		onEditClosed(event) {
			if (event?.rowId === this.rowId) {
				this.releaseEditLock(this.rowId)
			}
		},
		/**
		 * Releases a lock the editor took, and only that one: a lock taken with the button or held
		 * by someone else stays.
		 *
		 * @param {number} rowId The row whose lock the editor took
		 */
		async releaseEditLock(rowId) {
			if (!this.lockedForEdit) {
				return
			}
			this.lockedForEdit = false
			try {
				await axios.delete(generateOcsUrl('/apps/tables/api/2/tables/{tableId}/rows/{rowId}/lock', { tableId: this.tableId, rowId }))
				if (rowId === this.rowId) {
					this.lock = null
				}
			} catch (e) {
				// The lock runs out by itself; the next poll shows its state.
			}
		},
		/**
		 * @return {Promise<boolean>} Whether this user now holds the lock
		 */
		async take() {
			this.busy = true
			try {
				const response = await axios.post(this.lockUrl)
				this.lock = response.data.ocs.data
				return true
			} catch (e) {
				if (e.response?.status === 423) {
					this.lock = e.response.data.ocs.data.lock
				} else {
					displayError(e, t('tables', 'Could not lock the row.'))
				}
				return false
			} finally {
				this.busy = false
			}
		},
		async release() {
			this.lockedForEdit = false
			this.busy = true
			try {
				await axios.delete(this.lockUrl)
				this.lock = null
			} catch (e) {
				displayError(e, t('tables', 'Could not unlock the row.'))
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.detail-row-lock {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	padding-inline: 16px;
}

.detail-row-lock :deep(.notecard) {
	margin: 0;
}

.detail-row-lock__until {
	color: var(--color-text-maxcontrast);
	margin-inline-start: 4px;
}
</style>
