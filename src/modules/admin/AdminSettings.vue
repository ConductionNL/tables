<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('tables', 'Tables')"
		:description="t('tables', 'A table or view with more rows than this reads one page at a time from the server. Set 0 to always load every row.')">
		<form class="tables-admin" @submit.prevent="save">
			<NcTextField v-model="threshold"
				type="number"
				min="0"
				step="1"
				:label="t('tables', 'Rows before the table view pages')"
				:error="!isValid"
				:helper-text="isValid ? '' : t('tables', 'Enter a whole number, 0 or more.')"
				data-cy="rowsPagingThreshold" />
			<NcButton type="submit" variant="primary" :disabled="!isValid || saving">
				{{ t('tables', 'Save') }}
			</NcButton>
		</form>
	</NcSettingsSection>
	<AdminTemplates />
</template>

<script>
import { NcButton, NcSettingsSection, NcTextField } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { translate as t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { rowsPagingThreshold } from '../../shared/utils/rowsPaging.js'
import '@nextcloud/password-confirmation/style.css'
import AdminTemplates from './AdminTemplates.vue'

export default {
	name: 'AdminSettings',

	components: {
		AdminTemplates,
		NcButton,
		NcSettingsSection,
		NcTextField,
	},

	data() {
		return {
			threshold: String(rowsPagingThreshold()),
			saving: false,
		}
	},

	computed: {
		isValid() {
			return /^\d+$/.test(String(this.threshold).trim())
		},
	},

	methods: {
		async save() {
			if (!this.isValid) {
				return
			}
			this.saving = true
			try {
				await confirmPassword()
				await axios.post(
					generateOcsUrl('apps/provisioning_api/api/v1/config/apps/{appId}/{key}', { appId: 'tables', key: 'rowsPagingThreshold' }),
					{ value: String(Number(this.threshold.trim())) },
				)
				showSuccess(t('tables', 'Saved'))
			} catch (error) {
				if (error?.name !== 'PasswordConfirmationCancelledError') {
					showError(t('tables', 'Could not save the setting'))
				}
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.tables-admin {
	display: flex;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	max-width: 500px;
}
</style>
