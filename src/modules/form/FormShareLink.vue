<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="form-share-link" data-cy="formShareLink">
		<NcButton v-if="!url"
			variant="secondary"
			:disabled="sharing"
			data-cy="formShareLinkCreate"
			@click="share">
			<template #icon>
				<LinkIcon :size="20" />
			</template>
			{{ t('tables', 'Share by link') }}
		</NcButton>
		<template v-else>
			<NcInputField :model-value="url"
				:label="t('tables', 'Link for submitting without an account')"
				readonly
				data-cy="formShareLinkUrl" />
			<NcButton variant="secondary" data-cy="formShareLinkCopy" @click="copy">
				<template #icon>
					<ContentCopy :size="20" />
				</template>
				{{ t('tables', 'Copy link') }}
			</NcButton>
		</template>
		<NcNoteCard v-if="unavailable" type="info" data-cy="formShareLinkUnavailable">
			{{ t('tables', 'Your administrator has not turned on forms for people without an account.') }}
		</NcNoteCard>
	</div>
</template>

<script>
import { NcButton, NcInputField, NcNoteCard } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import LinkIcon from 'vue-material-design-icons/Link.vue'

export default {
	name: 'FormShareLink',
	components: {
		ContentCopy,
		LinkIcon,
		NcButton,
		NcInputField,
		NcNoteCard,
	},
	props: {
		contextId: {
			type: Number,
			required: true,
		},
		pageId: {
			type: Number,
			required: true,
		},
	},
	data() {
		return {
			url: null,
			sharing: false,
			unavailable: false,
		}
	},
	methods: {
		t,
		async share() {
			this.sharing = true
			this.unavailable = false
			try {
				const response = await axios.post(generateOcsUrl('/apps/tables/api/2/contexts/{contextId}/pages/{pageId}/share', { contextId: this.contextId, pageId: this.pageId }))
				this.url = response.data.ocs.data.url
			} catch (e) {
				if (e?.response?.status === 404) {
					this.unavailable = true
				} else {
					showError(e?.response?.data?.ocs?.data?.message ?? t('tables', 'Could not create the link'))
				}
			} finally {
				this.sharing = false
			}
		},
		async copy() {
			try {
				await navigator.clipboard.writeText(this.url)
				showSuccess(t('tables', 'Link copied'))
			} catch (e) {
				showError(t('tables', 'Could not copy the link'))
			}
		},
	},
}
</script>

<style scoped>
.form-share-link {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-end: calc(var(--default-grid-baseline) * 4);
}
</style>
