<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="application-shell" :data-phase="phase">
		<NcEmptyContent v-if="phase === 'loading'"
			:name="t('tables', 'Loading application')">
			<template #icon>
				<NcLoadingIcon :size="64" />
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="phase === 'notFound'"
			:name="t('tables', 'This application could not be found')" />
		<NcEmptyContent v-else-if="phase === 'missingApps'"
			:name="t('tables', 'This application needs an app that is not enabled')"
			:description="missing.join(', ')"
			data-cy="application-missing-apps">
			<template v-if="isAdmin" #action>
				<NcButton :href="appsUrl">
					{{ t('tables', 'Install or enable in Apps') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<NcEmptyContent v-else-if="phase === 'setup'"
			:name="t('tables', 'This application has to be set up first')">
			<template #action>
				<NcButton @click="$emit('setup-done')">
					{{ t('tables', 'Done') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<slot v-else />
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import { missingApps, shellPhase } from './applicationShell.js'

export default {
	name: 'ApplicationShell',

	components: {
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
	},

	props: {
		loading: {
			type: Boolean,
			default: false,
		},
		application: {
			type: Object,
			default: null,
		},
		enabledApps: {
			type: Array,
			default: () => [],
		},
		setupDone: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['setup-done'],

	computed: {
		phase() {
			return shellPhase({
				loading: this.loading,
				application: this.application,
				enabledApps: this.enabledApps,
				setupDone: this.setupDone,
			})
		},
		missing() {
			return missingApps(this.application, this.enabledApps)
		},
		isAdmin() {
			return getCurrentUser()?.isAdmin === true
		},
		appsUrl() {
			return generateUrl('/settings/apps')
		},
	},
}
</script>
