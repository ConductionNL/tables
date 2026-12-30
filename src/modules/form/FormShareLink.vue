<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="form-share-link" data-cy="formShareLink">
		<NcNoteCard v-if="!enabled" type="warning" data-cy="formShareLinkOff">
			{{ t('tables', 'Your administrator has turned off forms for people without an account. The links below do not open the form until they are turned on again.') }}
		</NcNoteCard>
		<ul v-if="links.length > 0" class="form-share-link__list" :aria-label="t('tables', 'Links of this form')">
			<li v-for="link in links" :key="link.id" class="form-share-link__item" data-cy="formShareLinkItem">
				<NcInputField :model-value="link.url"
					:label="t('tables', 'Link for submitting without an account')"
					readonly
					data-cy="formShareLinkUrl" />
				<NcButton variant="secondary" data-cy="formShareLinkCopy" @click="copy(link)">
					<template #icon>
						<ContentCopy :size="20" />
					</template>
					{{ t('tables', 'Copy link') }}
				</NcButton>
				<NcButton variant="tertiary"
					:aria-label="t('tables', 'Delete link')"
					data-cy="formShareLinkDelete"
					@click="remove(link)">
					<template #icon>
						<DeleteOutline :size="20" />
					</template>
				</NcButton>
			</li>
		</ul>
		<NcButton v-if="enabled"
			variant="secondary"
			:disabled="sharing"
			data-cy="formShareLinkCreate"
			@click="share">
			<template #icon>
				<LinkIcon :size="20" />
			</template>
			{{ links.length > 0 ? t('tables', 'Add another link') : t('tables', 'Share by link') }}
		</NcButton>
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
import { getCapabilities } from '@nextcloud/capabilities'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import LinkIcon from 'vue-material-design-icons/Link.vue'

export default {
	name: 'FormShareLink',
	components: {
		ContentCopy,
		DeleteOutline,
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
			links: [],
			sharing: false,
			unavailable: false,
			enabled: getCapabilities()?.tables?.publicForms !== false,
		}
	},
	computed: {
		sharesUrl() {
			return generateOcsUrl('/apps/tables/api/2/applications/{contextId}/pages/{pageId}/shares', { contextId: this.contextId, pageId: this.pageId })
		},
	},
	async mounted() {
		try {
			const response = await axios.get(this.sharesUrl)
			this.links = response.data.ocs.data
		} catch (e) {
			showError(t('tables', 'Could not load the links of this form'))
		}
	},
	methods: {
		t,
		async share() {
			this.sharing = true
			this.unavailable = false
			try {
				await axios.post(generateOcsUrl('/apps/tables/api/2/applications/{contextId}/pages/{pageId}/share', { contextId: this.contextId, pageId: this.pageId }))
				const response = await axios.get(this.sharesUrl)
				this.links = response.data.ocs.data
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
		async copy(link) {
			try {
				await navigator.clipboard.writeText(link.url)
				showSuccess(t('tables', 'Link copied'))
			} catch (e) {
				showError(t('tables', 'Could not copy the link'))
			}
		},
		async remove(link) {
			try {
				await axios.delete(generateOcsUrl('/apps/tables/api/2/applications/{contextId}/pages/{pageId}/shares/{shareId}', { contextId: this.contextId, pageId: this.pageId, shareId: link.id }))
				this.links = this.links.filter((other) => other.id !== link.id)
			} catch (e) {
				showError(t('tables', 'Could not delete the link'))
			}
		},
	},
}
</script>

<style scoped>
.form-share-link {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-end: calc(var(--default-grid-baseline) * 4);
}

.form-share-link__list {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	width: 100%;
}

.form-share-link__item {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
