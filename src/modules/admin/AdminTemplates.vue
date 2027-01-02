<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('tables', 'Application templates')"
		:description="t('tables', 'Templates saved by users. A template made instance-wide is offered to everyone when they create an application.')">
		<NcLoadingIcon v-if="loading" :size="32" />
		<p v-else-if="templates.length === 0" data-cy="adminTemplatesEmpty">
			{{ t('tables', 'No templates have been saved yet.') }}
		</p>
		<ul v-else class="tables-admin-templates" data-cy="adminTemplates">
			<li v-for="template in templates" :key="template.id" class="tables-admin-templates__item">
				<span class="tables-admin-templates__name">{{ template.name }}</span>
				<span class="tables-admin-templates__owner">{{ template.ownerId }}</span>
				<NcCheckboxRadioSwitch type="switch"
					:model-value="template.instanceWide"
					:disabled="busyId === template.id"
					data-cy="adminTemplateInstanceWide"
					@update:model-value="setInstanceWide(template, $event)">
					{{ t('tables', 'For everyone') }}
				</NcCheckboxRadioSwitch>
			</li>
		</ul>
	</NcSettingsSection>
</template>

<script>
import { NcCheckboxRadioSwitch, NcLoadingIcon, NcSettingsSection } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'

export default {
	name: 'AdminTemplates',

	components: {
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcSettingsSection,
	},

	data() {
		return {
			templates: [],
			loading: true,
			busyId: null,
		}
	},

	async mounted() {
		try {
			this.templates = (await axios.get(generateOcsUrl('/apps/tables/api/2/templates/all'))).data.ocs.data
		} catch (error) {
			showError(t('tables', 'Could not load the templates'))
		} finally {
			this.loading = false
		}
	},

	methods: {
		t,

		async setInstanceWide(template, instanceWide) {
			this.busyId = template.id
			try {
				const updated = (await axios.put(
					generateOcsUrl('/apps/tables/api/2/templates/{templateId}/instance-wide', { templateId: template.id }),
					{ instanceWide },
				)).data.ocs.data
				this.templates = this.templates.map((item) => (item.id === updated.id ? updated : item))
			} catch (error) {
				showError(error.response?.data?.ocs?.data?.message ?? t('tables', 'Could not change the template'))
			} finally {
				this.busyId = null
			}
		},
	},
}
</script>

<style scoped>
.tables-admin-templates {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	max-width: 700px;
}

.tables-admin-templates__item {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 4);
}

.tables-admin-templates__name {
	flex: 1;
	font-weight: bold;
}

.tables-admin-templates__owner {
	color: var(--color-text-maxcontrast);
}
</style>
