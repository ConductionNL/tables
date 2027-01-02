<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('tables', 'Tables')"
		:description="t('tables', 'Form pages of an application can be shared by link, so people without an account can fill them in.')">
		<NcCheckboxRadioSwitch v-model="publicForms"
			type="switch"
			:disabled="saving"
			data-cy="tablesAdminPublicForms"
			@update:model-value="save">
			{{ t('tables', 'Allow forms for people without an account') }}
		</NcCheckboxRadioSwitch>
	</NcSettingsSection>
</template>

<script>
import { NcCheckboxRadioSwitch, NcSettingsSection } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'AdminSettings',
	components: {
		NcCheckboxRadioSwitch,
		NcSettingsSection,
	},
	data() {
		return {
			publicForms: loadState('tables', 'publicForms', false),
			saving: false,
		}
	},
	methods: {
		t,
		async save(enabled) {
			this.saving = true
			try {
				await axios.put(generateOcsUrl('/apps/tables/api/2/settings/public-forms'), { enabled })
			} catch (e) {
				this.publicForms = !enabled
				showError(t('tables', 'Could not save the setting'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>
