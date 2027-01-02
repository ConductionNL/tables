<!--
  - SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('tables', 'Application templates')"
		:description="t('tables', 'Every template saved on this instance. A template for everyone is offered to all users when they create an application, without its rows.')"
		data-cy="adminTemplates">
		<p v-if="loadFailed">
			{{ t('tables', 'Could not load the templates.') }}
		</p>
		<p v-else-if="templates.length === 0 && !loading">
			{{ t('tables', 'No templates yet.') }}
		</p>
		<ul v-else class="admin-templates">
			<li v-for="template in templates" :key="template.id" data-cy="adminTemplate">
				<NcCheckboxRadioSwitch :model-value="template.instanceWide"
					type="switch"
					:disabled="savingId === template.id"
					@update:model-value="setInstanceWide(template, $event)">
					{{ t('tables', '{name} by {owner}, for everyone', { name: template.name, owner: template.ownerId }) }}
				</NcCheckboxRadioSwitch>
			</li>
		</ul>
	</NcSettingsSection>
</template>

<script>
import { NcCheckboxRadioSwitch, NcSettingsSection } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import displayError from '../../shared/utils/displayError.js'

/**
 * The list of every application template, in which an admin chooses the ones offered to everyone.
 */
export default {
	name: 'AdminTemplates',

	components: {
		NcCheckboxRadioSwitch,
		NcSettingsSection,
	},

	data() {
		return {
			templates: [],
			loading: true,
			loadFailed: false,
			savingId: null,
		}
	},

	async mounted() {
		try {
			this.templates = (await axios.get(generateOcsUrl('/apps/tables/api/2/templates/all'))).data.ocs.data
		} catch (e) {
			this.loadFailed = true
		} finally {
			this.loading = false
		}
	},

	methods: {
		t,
		async setInstanceWide(template, instanceWide) {
			this.savingId = template.id
			try {
				const saved = (await axios.put(generateOcsUrl('/apps/tables/api/2/templates/{templateId}/instance-wide', { templateId: template.id }), { instanceWide })).data.ocs.data
				this.templates = this.templates.map(candidate => candidate.id === saved.id ? saved : candidate)
			} catch (e) {
				displayError(e, t('tables', 'Could not change who may use the template.'))
			} finally {
				this.savingId = null
			}
		},
	},
}
</script>

<style scoped>
.admin-templates {
	max-width: 600px;
}
</style>
