<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="t('tables', 'Import an application')"
		size="normal"
		data-cy="importApplicationFileModal"
		@closing="close">
		<div class="application-file">
			<section>
				<h3>{{ t('tables', 'From an application file') }}</h3>
				<p>{{ t('tables', 'Choose a .tablesapp file that was downloaded from Tables. You see what it will create before anything is imported.') }}</p>
				<p v-if="initialFile">
					{{ initialFile.name }}
				</p>
				<input v-else
					ref="file"
					type="file"
					:accept="accept"
					:aria-label="t('tables', 'Application file')"
					data-cy="importApplicationFileInput"
					@change="onFileChosen">
				<NcLoadingIcon v-if="loading" />
				<NcNoteCard v-if="error" type="error">
					{{ error }}
				</NcNoteCard>
				<div v-if="preview" class="application-file__preview" data-cy="importApplicationFilePreview">
					<h4>{{ t('tables', 'This import creates') }}</h4>
					<ul>
						<li v-for="table in previewTables" :key="table.slug">
							{{ table.slug }}
							<span v-if="rowCountOf(table.slug) > 0">
								{{ n('tables', '{count} row', '{count} rows', rowCountOf(table.slug), { count: rowCountOf(table.slug) }) }}
							</span>
						</li>
					</ul>
					<p v-if="previewPages > 0">
						{{ n('tables', '{count} page', '{count} pages', previewPages, { count: previewPages }) }}
					</p>
					<NcTextField v-model="fileName"
						:label="t('tables', 'Name of the new application')"
						:maxlength="200"
						data-cy="importApplicationFileName" />
				</div>
			</section>
			<section v-if="templates.length > 0">
				<h3>{{ t('tables', 'From an example') }}</h3>
				<ul class="application-file__templates" data-cy="applicationTemplates">
					<li v-for="template in templates" :key="template.slug">
						<div>
							<strong>{{ template.name }}</strong>
							<p>{{ template.description }}</p>
						</div>
						<NcButton v-if="chosenTemplate !== template"
							:disabled="loading"
							data-cy="applicationTemplateChoose"
							@click="chooseTemplate(template)">
							{{ t('tables', 'Create') }}
						</NcButton>
						<form v-else
							class="application-file__name"
							data-cy="applicationTemplateNameForm"
							@submit.prevent="createFromTemplate(template)">
							<NcTextField v-model="templateName"
								:label="t('tables', 'Name of the new application')"
								:maxlength="200"
								data-cy="applicationTemplateName" />
							<NcButton type="submit"
								variant="primary"
								:disabled="loading || templateName.trim() === ''"
								data-cy="applicationTemplateCreate">
								{{ t('tables', 'Create application') }}
							</NcButton>
						</form>
					</li>
				</ul>
			</section>
		</div>
		<template #actions>
			<NcButton @click="close">
				{{ t('tables', 'Cancel') }}
			</NcButton>
			<NcButton type="primary"
				:disabled="!preview || loading || fileName.trim() === ''"
				data-cy="importApplicationFileSubmit"
				@click="importFile">
				{{ t('tables', 'Import') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcDialog, NcButton, NcLoadingIcon, NcNoteCard, NcTextField } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { showSuccess } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'

export const APPLICATION_FILE_EXTENSION = '.tablesapp'

export default {
	name: 'ImportApplicationFile',
	components: { NcDialog, NcButton, NcLoadingIcon, NcNoteCard, NcTextField },
	props: {
		showModal: { type: Boolean, default: false },
		/** An application file to preview right away, such as one opened from Files. */
		initialFile: { type: [File, Blob], default: null },
	},
	emits: ['close', 'imported'],
	data() {
		return {
			accept: APPLICATION_FILE_EXTENSION + ',application/vnd.nextcloud.tables.app+zip,.zip',
			file: null,
			preview: null,
			templates: [],
			// the example the person is naming a new application for, and that name
			chosenTemplate: null,
			templateName: '',
			// the name the application from the file gets, the one in the file to start with
			fileName: '',
			loading: false,
			error: null,
		}
	},
	computed: {
		previewTables() {
			return (this.preview?.tables ?? []).filter(table => table.action !== 'refuse')
		},
		previewPages() {
			return (this.preview?.pages ?? []).length
		},
	},
	watch: {
		showModal: {
			immediate: true,
			handler(open) {
				if (!open) {
					return
				}
				this.loadTemplates()
				if (this.initialFile) {
					this.previewFile(this.initialFile)
				}
			},
		},
	},
	methods: {
		t,
		n,
		rowCountOf(slug) {
			return this.preview?.rowCounts?.[slug] ?? 0
		},
		async loadTemplates() {
			try {
				const response = await axios.get(generateOcsUrl('apps/tables/api/2/application-templates'))
				this.templates = response.data?.ocs?.data ?? []
			} catch (e) {
				this.templates = []
			}
		},
		async onFileChosen(event) {
			await this.previewFile(event.target.files?.[0] ?? null)
		},
		async previewFile(file) {
			this.file = file
			this.preview = null
			this.error = null
			if (!this.file) {
				return
			}
			this.loading = true
			try {
				const response = await axios.post(generateOcsUrl('apps/tables/api/2/archive/preview'), this.formData())
				this.preview = response.data?.ocs?.data ?? null
				this.fileName = this.preview?.application?.name ?? ''
			} catch (e) {
				this.error = this.messageOf(e, t('tables', 'This file cannot be imported.'))
			} finally {
				this.loading = false
			}
		},
		async importFile() {
			const data = this.formData()
			data.append('name', this.fileName.trim())
			await this.run(() => axios.post(generateOcsUrl('apps/tables/api/2/archive/import'), data))
		},
		chooseTemplate(template) {
			this.chosenTemplate = template
			this.templateName = template.name
		},
		async createFromTemplate(template) {
			const name = this.templateName.trim()
			await this.run(() => axios.post(generateOcsUrl('apps/tables/api/2/application-templates/' + encodeURIComponent(template.slug)), { name }))
		},
		async run(request) {
			this.loading = true
			this.error = null
			try {
				const response = await request()
				showSuccess(t('tables', 'The application was created.'))
				this.$emit('imported', response.data?.ocs?.data ?? {})
				this.close()
			} catch (e) {
				this.error = this.messageOf(e, t('tables', 'The application could not be created.'))
			} finally {
				this.loading = false
			}
		},
		formData() {
			const data = new FormData()
			data.append('archive', this.file)
			return data
		},
		messageOf(e, fallback) {
			return e?.response?.data?.ocs?.data?.message ?? fallback
		},
		close() {
			this.chosenTemplate = null
			this.templateName = ''
			this.fileName = ''
			this.file = null
			this.preview = null
			this.error = null
			this.$emit('close')
		},
	},
}
</script>

<style lang="scss" scoped>
.application-file {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);

	input[type='file'] {
		max-width: 100%;
	}

	&__name {
		display: flex;
		align-items: flex-end;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__templates li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: calc(var(--default-grid-baseline) * 2);
		padding-block: calc(var(--default-grid-baseline) * 2);
		border-bottom: 1px solid var(--color-border);

		button {
			flex-shrink: 0;
		}
	}
}
</style>
