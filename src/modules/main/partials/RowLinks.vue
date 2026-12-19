<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row-links" data-cy="rowLinks">
		<form v-if="canEdit" class="row-links__add" @submit.prevent="addLink">
			<NcTextField v-model="newUrl"
				:label="t('tables', 'Link to (paste a link to a row, table, application or file)')"
				type="url"
				:disabled="saving" />
			<NcButton type="submit"
				variant="primary"
				:disabled="saving || newUrl.trim() === ''">
				{{ t('tables', 'Add link') }}
			</NcButton>
		</form>

		<NcEmptyContent v-if="!loading && links.length === 0"
			:name="t('tables', 'No links yet')"
			:description="t('tables', 'Links to mails, cards, files and rows of other tables show up here.')" />

		<ul v-else class="row-links__list">
			<li v-for="link in links" :key="link.id" class="row-links__item">
				<div class="row-links__head">
					<NcChip :text="link.direction === 'incoming' ? t('tables', 'Links here') : linkTypeLabel(link.linkType)"
						:no-close="true" />
					<a v-if="link.url" :href="link.url" class="row-links__title">{{ titleOf(link) }}</a>
					<span v-else class="row-links__title">{{ titleOf(link) }}</span>
					<NcButton v-if="canEdit && link.direction === 'outgoing'"
						variant="tertiary"
						:aria-label="t('tables', 'Remove link to {title}', { title: titleOf(link) })"
						@click="removeLink(link)">
						<template #icon>
							<NcIconSvgWrapper :svg="IconClose" />
						</template>
					</NcButton>
				</div>
				<p v-if="link.note" class="row-links__note">
					{{ link.note }}
				</p>
				<NcReferenceList v-if="link.url" :text="link.url" :limit="1" />
			</li>
		</ul>
	</div>
</template>

<script>
import { NcButton, NcChip, NcEmptyContent, NcIconSvgWrapper, NcTextField } from '@nextcloud/vue'
import { NcReferenceList } from '@nextcloud/vue/components/NcRichText'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import IconClose from '@material-symbols/svg-400/outlined/close.svg?raw'

export default {
	name: 'RowLinks',
	components: {
		NcButton,
		NcChip,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcReferenceList,
		NcTextField,
	},
	props: {
		nodeCollection: {
			type: String,
			required: true,
		},
		nodeId: {
			type: Number,
			required: true,
		},
		rowId: {
			type: Number,
			required: true,
		},
		canEdit: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			IconClose,
			links: [],
			loading: true,
			saving: false,
			newUrl: '',
		}
	},
	computed: {
		baseUrl() {
			return generateOcsUrl(`/apps/tables/api/2/${this.nodeCollection}/${this.nodeId}/rows/${this.rowId}/links`)
		},
	},
	watch: {
		rowId() {
			this.load()
		},
	},
	mounted() {
		this.load()
	},
	methods: {
		t,
		async load() {
			this.loading = true
			try {
				const res = await axios.get(this.baseUrl)
				this.links = res.data.ocs.data
			} catch (e) {
				showError(t('tables', 'Could not load the links of this row'))
			} finally {
				this.loading = false
			}
		},
		async addLink() {
			this.saving = true
			try {
				await axios.post(this.baseUrl, { url: this.newUrl.trim() })
				this.newUrl = ''
				await this.load()
			} catch (e) {
				showError(e?.response?.data?.ocs?.data?.message ?? t('tables', 'Could not add the link'))
			} finally {
				this.saving = false
			}
		},
		async removeLink(link) {
			try {
				await axios.delete(`${this.baseUrl}/${link.id}`)
				this.links = this.links.filter(l => l.id !== link.id)
			} catch (e) {
				showError(t('tables', 'Could not remove the link'))
			}
		},
		titleOf(link) {
			// The summary describes the target, which for an incoming link is this row
			if (link.direction === 'incoming') {
				return link.sourceType === 'tables_row'
					? t('tables', 'Row {id}', { id: link.sourceId })
					: `${link.sourceType} ${link.sourceId}`
			}
			if (link.summary?.title) {
				return link.summary.table
					? t('tables', '{title} in {table}', { title: link.summary.title, table: link.summary.table })
					: link.summary.title
			}
			return `${link.targetType} ${link.targetId}`
		},
		linkTypeLabel(linkType) {
			return {
				related: t('tables', 'Related'),
				correspondence: t('tables', 'Correspondence'),
				attachment: t('tables', 'Attachment'),
				parent: t('tables', 'Parent'),
			}[linkType] ?? linkType
		},
	},
}
</script>

<style lang="scss" scoped>
.row-links {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	min-width: 0;
}

.row-links__add {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);

	> :first-child {
		flex: 1 1 200px;
		min-width: 0;
	}
}

.row-links__list {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.row-links__head {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	min-width: 0;
}

.row-links__title {
	flex: 1 1 auto;
	min-width: 0;
	overflow-wrap: anywhere;
}

.row-links__note {
	color: var(--color-text-maxcontrast);
}
</style>
