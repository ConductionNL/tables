<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="t('tables', 'Create an application')"
		size="normal"
		data-cy="createContextModal"
		@closing="actionCancel">
		<div class="modal__content">
			<div v-if="appTemplates.length > 0 || examples.length > 0" class="row space-T" data-cy="createContextTemplates">
				<div class="col-2 block space-R space-B">
					<NcTile
						:title="t('tables', 'Empty application')"
						:body="t('tables', 'Start without tables or pages.')"
						:active="templateId === null && exampleSlug === null"
						:tabbable="true"
						@set-template="chooseEmpty" />
				</div>
				<div v-for="template in appTemplates" :key="template.id" class="col-2 block space-R space-B">
					<NcTile
						:title="template.name"
						:body="templateBody(template)"
						:active="templateId === template.id"
						:tabbable="true"
						data-cy="createContextTemplate"
						@set-template="chooseTemplate(template)" />
					<NcButton
						v-if="ownsTemplate(template)"
						type="tertiary"
						:aria-label="t('tables', 'Delete template {name}', { name: template.name })"
						:title="t('tables', 'Delete template')"
						data-cy="createContextTemplateDelete"
						@click.prevent="deleteTemplate(template)">
						<template #icon>
							<DeleteOutline :size="20" />
						</template>
					</NcButton>
				</div>
				<div v-for="example in examples" :key="'example-' + example.slug" class="col-2 block space-R space-B">
					<NcTile
						:title="example.name"
						:body="example.description || t('tables', 'Example application with its tables, pages and example rows.')"
						:active="exampleSlug === example.slug"
						:tabbable="true"
						data-cy="createContextExample"
						@set-template="chooseExample(example)" />
				</div>
			</div>
			<div class="row space-T">
				<div class="col-4 mandatory">
					{{ t('tables', 'Title') }}
				</div>
				<div class="col-4 content-emoji">
					<NcIconPicker v-if="!fromTemplate" :close-on-select="true" @select="setIcon">
						<NcButton
							type="tertiary"
							:aria-label="t('tables', 'Select icon for the application')"
							:title="t('tables', 'Select icon')"
							@click.prevent>
							<template #icon>
								<NcIconSvgWrapper :svg="icon.svg" />
							</template>
						</NcButton>
					</NcIconPicker>
					<input ref="titleInput" v-model="title" :class="{ missing: errorTitle }" type="text" data-cy="createContextTitle"
						:placeholder="t('tables', 'Title of the new application')" @input="titleChangedManually">
				</div>
			</div>
			<div v-if="!fromTemplate" class="col-4 row space-T">
				<div class="col-4">
					{{ t('tables', 'Description') }}
				</div>
				<input v-model="description" type="text" data-cy="createContextDes"
					:placeholder="t('tables', 'Description of the new application')">
			</div>
			<div v-if="!fromTemplate" class="col-4 row space-T">
				<div class="col-4">
					{{ t('tables', 'Resources') }}
				</div>
				<NcContextResource v-model:resources="resources" v-model:receivers="receivers" />
			</div>
			<div v-if="!fromTemplate" class="row space-T">
				<div data-cy="createContextShowInNavSwitch">
					<NcActionCheckbox :model-value="showInNavigationDefault" @change="changeDisplayMode">
						{{ t('tables', 'Show in app list') }}
					</NcActionCheckbox>
				</div>
				<p class="nav-display-subtext">
					{{ t('tables', 'This can be overridden by a per-account preference') }}
				</p>
			</div>
			<div class="row space-R row space-T">
				<div class="fix-col-4 end">
					<NcButton type="primary" :aria-label="t('tables', 'Create application')" data-cy="createContextSubmitBtn" @click="submit">
						{{ t('tables', 'Create application') }}
					</NcButton>
				</div>
			</div>
		</div>
	</NcDialog>
</template>

<script>
import { NcDialog, NcButton, NcIconSvgWrapper, NcActionCheckbox } from '@nextcloud/vue'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import NcTile from '../../shared/components/ncTile/NcTile.vue'
import '@nextcloud/dialogs/style.css'
import NcContextResource from '../../shared/components/ncContextResource/NcContextResource.vue'
import NcIconPicker from '../../shared/components/ncIconPicker/NcIconPicker.vue'
import svgHelper from '../../shared/components/ncIconPicker/mixins/svgHelper.js'
import permissionBitmask from '../../shared/components/ncContextResource/mixins/permissionBitmask.js'
import { getCurrentUser } from '@nextcloud/auth'
import { NAV_ENTRY_MODE } from '../../shared/constants.ts'
import { createThenLoad } from '../../shared/utils/createThenLoad.js'
import { useTablesStore } from '../../store/store.js'
import { mapActions } from 'pinia'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'

export default {
	name: 'CreateContext',
	components: {
		NcDialog,
		NcIconPicker,
		NcButton,
		NcIconSvgWrapper,
		NcContextResource,
		NcActionCheckbox,
		NcTile,
		DeleteOutline,
	},
	mixins: [svgHelper, permissionBitmask],
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
	},
	emits: [
		'close',
	],
	data() {
		return {
			title: '',
			icon: {
				name: this.randomIcon(),
				svg: null,
			},
			customTitleChosen: false,
			errorTitle: false,
			description: '',
			resources: [],
			receivers: [],
			showInNavigationDefault: false,
			appTemplates: [],
			templateId: null,
			// the shipped example applications, and the one chosen
			examples: [],
			exampleSlug: null,
		}
	},
	computed: {
		/** an application made from a template or an example takes its icon, description and display from it */
		fromTemplate() {
			return this.templateId !== null || this.exampleSlug !== null
		},
	},
	watch: {
		title() {
			if (this.title.length >= 200) {
				showError(t('tables', 'The title character limit is 200 characters. Please use a shorter title.'))
				this.title = this.title.slice(0, 199)
			}
		},
		showModal() {
			// every time when the modal opens chose a new icon
			this.setIcon(this.randomIcon())
			// this.$nextTick(() => this.$refs.titleInput?.focus())
			if (this.showModal) {
				this.loadAppTemplates()
			}
		},
	},
	async mounted() {
		await this.setIcon(this.randomIcon())
	},
	methods: {
		...mapActions(useTablesStore, ['insertNewContext', 'loadContext']),
		templateBody(template) {
			if (template.hasRows) {
				return t('tables', 'Template with its tables, pages, menu and rows.')
			}
			return template.instanceWide ? t('tables', 'Template for everyone, with its tables, pages and menu.') : t('tables', 'Template with its tables, pages and menu.')
		},
		titleChangedManually() {
			this.customTitleChosen = true
		},
		async setIcon(iconName) {
			this.icon.name = iconName
			this.icon.svg = await this.getContextIcon(iconName)
		},
		actionCancel() {
			this.reset()
			this.$emit('close')
		},
		async submit() {
			if (this.title === '') {
				showError(t('tables', 'Cannot create new application. Title is missing.'))
				this.errorTitle = true
			} else {
				const newContextId = this.exampleSlug !== null
					? await this.createFromExample()
					: (this.templateId === null ? await this.sendNewContextToBE() : await this.createFromTemplate())
				if (newContextId) {
					await this.$router.push('/application/' + newContextId)
					this.actionCancel()
				}
			}
		},
		randomIcon() {
			const iconNames = ['alarm', 'apps', 'bank', 'bell', 'book', 'briefcase', 'camera', 'cellphone', 'earth', 'equalizer', 'file', 'football', 'heart', 'home', 'laptop', 'lightbulb', 'lock', 'movie', 'newspaper', 'rocket', 'star']
			return iconNames[~~(Math.random() * iconNames.length)]
		},
		async sendNewContextToBE() {
			const dataResources = this.resources.map(resource => {
				return {
					id: parseInt(resource.id),
					type: parseInt(resource.nodeType),
					permissions: this.getPermissionBitmaskFromBools(true /* ensure read permission is always true */, resource.permissionCreate, resource.permissionUpdate, resource.permissionDelete),
				}
			})
			const data = {
				name: this.title,
				iconName: this.icon.name,
				description: this.description,
				nodes: dataResources,
			}
			// adding share to oneself to have navigation display control
			this.receivers.push(
				{
					id: getCurrentUser().uid,
					displayName: getCurrentUser().uid,
					icon: 'icon-user',
					isUser: true,
					key: 'user-' + getCurrentUser().uid,
				})
			const displayMode = this.showInNavigation ? 'NAV_ENTRY_MODE_ALL' : 'NAV_ENTRY_MODE_HIDDEN'
			const res = await this.insertNewContext({ data, previousReceivers: [], receivers: this.receivers, displayMode: NAV_ENTRY_MODE[displayMode] })
			if (res) {
				return res.id
			} else {
				showError(t('tables', 'Could not create new application'))
			}
		},
		async loadAppTemplates() {
			try {
				this.appTemplates = (await axios.get(generateOcsUrl('/apps/tables/api/2/templates'))).data.ocs.data
			} catch (e) {
				this.appTemplates = []
			}
			try {
				this.examples = (await axios.get(generateOcsUrl('/apps/tables/api/2/application-templates'))).data.ocs.data ?? []
			} catch (e) {
				this.examples = []
			}
		},
		ownsTemplate(template) {
			return template.ownerId === getCurrentUser()?.uid
		},
		async deleteTemplate(template) {
			let confirmed = false
			try {
				confirmed = await showConfirmation({
					name: t('tables', 'Delete template'),
					text: t('tables', 'Delete the template {name}? Applications made from it stay.', { name: template.name }),
					labelConfirm: t('tables', 'Delete'),
					labelReject: t('tables', 'Cancel'),
				})
			} catch {
				// Closing the dialog keeps the template
			}
			if (!confirmed) {
				return
			}
			try {
				await axios.delete(generateOcsUrl('/apps/tables/api/2/templates/{templateId}', { templateId: template.id }))
			} catch (e) {
				showError(e.response?.data?.ocs?.data?.message ?? t('tables', 'Could not delete the template'))
				return
			}
			this.appTemplates = this.appTemplates.filter(({ id }) => id !== template.id)
			if (this.templateId === template.id) {
				this.chooseEmpty()
			}
		},
		chooseEmpty() {
			this.templateId = null
			this.exampleSlug = null
		},
		chooseTemplate(template) {
			this.templateId = template.id
			this.exampleSlug = null
		},
		chooseExample(example) {
			this.templateId = null
			this.exampleSlug = example.slug
			if (!this.customTitleChosen) {
				this.title = example.name
			}
		},
		async createFromExample() {
			try {
				return await createThenLoad(
					async () => (await axios.post(generateOcsUrl('/apps/tables/api/2/application-templates/{slug}', { slug: this.exampleSlug }), { name: this.title })).data.ocs.data.context,
					id => this.loadContext({ id }),
				)
			} catch (e) {
				showError(e.response?.data?.ocs?.data?.message ?? t('tables', 'Could not create the application from the example'))
				return null
			}
		},
		async createFromTemplate() {
			try {
				return await createThenLoad(
					async () => (await axios.post(generateOcsUrl('/apps/tables/api/2/templates/{templateId}/applications', { templateId: this.templateId }), { name: this.title })).data.ocs.data.context,
					id => this.loadContext({ id }),
				)
			} catch (e) {
				showError(e.response?.data?.ocs?.data?.message ?? t('tables', 'Could not create the application from the template'))
				return null
			}
		},
		changeDisplayMode() {
			this.showInNavigation = !this.showInNavigation
		},
		reset() {
			this.title = ''
			this.errorTitle = false
			this.setIcon(this.randomIcon())
			this.customTitleChosen = false
			this.showInNavigationDefault = false
			this.templateId = null
			this.exampleSlug = null
		},
	},
}
</script>

<style lang="scss" scoped>
.modal__content {
	padding-inline-end: 0 !important;

	.content-emoji {
		display: inline-flex;
		align-items: center;
	}

	.nav-display-subtext {
		color: var(--color-text-maxcontrast)
	}

	li {
		list-style: none;
	}
}
</style>
