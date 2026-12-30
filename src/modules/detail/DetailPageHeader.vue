<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<header class="detail-page-header" data-cy="detailPageHeader">
		<NcButton variant="tertiary"
			:aria-label="t('tables', 'Back to the list')"
			data-cy="detailPageBack"
			@click="$emit('back')">
			<template #icon>
				<ArrowLeft :size="20" />
			</template>
		</NcButton>
		<h2 class="detail-page-header__title" data-cy="detailPageRowTitle">
			{{ title }}
		</h2>
		<NcChip v-if="status"
			class="detail-page-header__status"
			:text="status"
			no-close
			data-cy="detailPageStatus" />
		<div class="detail-page-header__actions">
			<NcButton v-if="canShare"
				variant="secondary"
				:aria-label="isMobile ? t('tables', 'Share') : undefined"
				data-cy="detailPageShare"
				@click="$emit('share')">
				<template #icon>
					<ShareVariantOutline :size="20" />
				</template>
				<template v-if="!isMobile" #default>
					{{ t('tables', 'Share') }}
				</template>
			</NcButton>
			<NcActions :aria-label="t('tables', 'More actions')" force-menu data-cy="detailPageMore">
				<NcActionButton v-if="lockState.canTake"
					:close-after-click="true"
					data-cy="detailRowLockButton"
					@click="$emit('lock')">
					<template #icon>
						<LockOutline :size="20" />
					</template>
					{{ t('tables', 'Lock') }}
				</NcActionButton>
				<NcActionButton v-else-if="lockState.lockedByMe"
					:close-after-click="true"
					data-cy="detailRowUnlockButton"
					@click="$emit('unlock')">
					<template #icon>
						<LockOpenVariantOutline :size="20" />
					</template>
					{{ t('tables', 'Unlock') }}
				</NcActionButton>
				<NcActionButton v-else-if="lockState.canBreak"
					:close-after-click="true"
					data-cy="detailRowBreakLockButton"
					@click="$emit('unlock')">
					<template #icon>
						<LockOpenVariantOutline :size="20" />
					</template>
					{{ t('tables', 'Release the lock of {user}', { user: lockState.holder }) }}
				</NcActionButton>
				<NcActionButton :close-after-click="true" data-cy="detailPageCopyLink" @click="$emit('copy-link')">
					<template #icon>
						<LinkVariant :size="20" />
					</template>
					{{ t('tables', 'Copy link') }}
				</NcActionButton>
				<NcActionRouter v-if="tableRoute"
					:to="tableRoute"
					:close-after-click="true"
					data-cy="detailPageOpenInTable">
					<template #icon>
						<TableIcon :size="20" />
					</template>
					{{ t('tables', 'Open in table') }}
				</NcActionRouter>
				<NcActionButton v-if="canManage"
					:close-after-click="true"
					data-cy="detailPageSidebarEditor"
					@click="$emit('edit-sidebar')">
					<template #icon>
						<DockRight :size="20" />
					</template>
					{{ t('tables', 'Edit the sidebar') }}
				</NcActionButton>
				<NcActionButton v-if="canDelete"
					:close-after-click="true"
					data-cy="detailPageDelete"
					@click="$emit('delete')">
					<template #icon>
						<TrashCanOutline :size="20" />
					</template>
					{{ t('tables', 'Delete') }}
				</NcActionButton>
			</NcActions>
			<NcButton variant="secondary"
				:aria-label="sidebarOpen ? t('tables', 'Close the sidebar') : t('tables', 'Open the sidebar')"
				:aria-pressed="sidebarOpen ? 'true' : 'false'"
				data-cy="detailPageActivity"
				@click="$emit('toggle-sidebar')">
				<template #icon>
					<DockRight :size="20" />
				</template>
			</NcButton>
		</div>
	</header>
</template>

<script>
import { NcActionButton, NcActionRouter, NcActions, NcButton, NcChip } from '@nextcloud/vue'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { translate as t } from '@nextcloud/l10n'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import DockRight from 'vue-material-design-icons/DockRight.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import LockOpenVariantOutline from 'vue-material-design-icons/LockOpenVariantOutline.vue'
import LockOutline from 'vue-material-design-icons/LockOutline.vue'
import ShareVariantOutline from 'vue-material-design-icons/ShareVariantOutline.vue'
import TableIcon from 'vue-material-design-icons/Table.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'

/**
 * The header of a detail page: Back to the list, the row's title and status, Share, the more
 * menu (lock, copy link, open in table, the sidebar editor, delete) and the sidebar toggle,
 * in that keyboard order.
 */
export default {
	name: 'DetailPageHeader',
	components: {
		ArrowLeft,
		DockRight,
		LinkVariant,
		LockOpenVariantOutline,
		LockOutline,
		NcActionButton,
		NcActionRouter,
		NcActions,
		NcButton,
		NcChip,
		ShareVariantOutline,
		TableIcon,
		TrashCanOutline,
	},
	props: {
		title: {
			type: String,
			required: true,
		},
		// The label of the row's status, empty when its table has no status column
		status: {
			type: String,
			default: '',
		},
		canShare: {
			type: Boolean,
			default: false,
		},
		canDelete: {
			type: Boolean,
			default: false,
		},
		// Managers of the application edit the sidebar of the page
		canManage: {
			type: Boolean,
			default: false,
		},
		// {canTake, lockedByMe, canBreak, holder}, as the row lock reports it
		lockState: {
			type: Object,
			default: () => ({ canTake: false, lockedByMe: false, canBreak: false, holder: '' }),
		},
		// The row in its table, for the users who may open the table itself
		tableRoute: {
			type: Object,
			default: null,
		},
		sidebarOpen: {
			type: Boolean,
			default: false,
		},
	},
	emits: ['back', 'share', 'lock', 'unlock', 'copy-link', 'edit-sidebar', 'delete', 'toggle-sidebar'],
	setup() {
		return { isMobile: useIsMobile() }
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.detail-page-header {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));
	margin-inline: calc(2 * var(--default-grid-baseline));
	margin-block-end: calc(2 * var(--default-grid-baseline));
	min-width: 0;

	&__title {
		margin: 0;
		font-size: 1.3em;
		min-width: 0;
		overflow-wrap: anywhere;
	}

	&__actions {
		display: flex;
		gap: var(--default-grid-baseline);
		margin-inline-start: auto;
	}
}
</style>
