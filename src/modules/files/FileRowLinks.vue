<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="file-row-links">
		<NcLoadingIcon v-if="loading" />
		<NcEmptyContent v-else-if="error" :name="t('tables', 'Could not load the linked rows')" />
		<NcEmptyContent v-else-if="links.length === 0" :name="t('tables', 'No rows link to this file')" />
		<ul v-else class="file-row-links__list">
			<li v-for="link in links" :key="link.id" class="file-row-links__item">
				<a :href="link.url" class="file-row-links__title">{{ t('tables', 'Row {id}', { id: link.sourceId }) }}</a>
				<p v-if="link.note" class="file-row-links__note">
					{{ link.note }}
				</p>
				<NcReferenceList :text="link.url" :limit="1" />
			</li>
		</ul>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { NcReferenceList } from '@nextcloud/vue/components/NcRichText'

export default {
	name: 'FileRowLinks',

	components: { NcEmptyContent, NcLoadingIcon, NcReferenceList },

	props: {
		/** The file open in the Files sidebar */
		node: {
			type: Object,
			default: null,
		},
		/** Whether this tab is the one shown */
		active: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			links: [],
			loading: false,
			error: false,
			loadedFor: null,
		}
	},

	watch: {
		node() {
			this.load()
		},
		active() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		async load() {
			const fileId = this.node?.fileid
			if (!this.active || !fileId || this.loadedFor === fileId) {
				return
			}
			this.loadedFor = fileId
			this.loading = true
			this.error = false
			try {
				const res = await axios.get(generateOcsUrl('/apps/tables/api/2/links'), {
					params: { targetType: 'file', targetId: String(fileId) },
				})
				this.links = (res.data?.ocs?.data ?? []).filter((link) => link.url)
			} catch (e) {
				this.links = []
				this.error = true
				this.loadedFor = null
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.file-row-links__list {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	padding: calc(var(--default-grid-baseline) * 2) 0;
}

.file-row-links__title {
	font-weight: bold;
}

.file-row-links__note {
	color: var(--color-text-maxcontrast);
}
</style>
