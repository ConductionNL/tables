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
			:name="t('tables', 'This application could not be found')"
			:description="t('tables', 'It does not exist, or you may not open it.')"
			data-cy="application-not-found">
			<template #action>
				<NcButton :href="tablesUrl">
					{{ t('tables', 'Back to Tables') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<slot v-else />
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import { generateUrl } from '@nextcloud/router'
import { shellPhase } from './applicationShell.js'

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
	},

	computed: {
		phase() {
			return shellPhase({
				loading: this.loading,
				application: this.application,
			})
		},
		tablesUrl() {
			return generateUrl('/apps/tables/')
		},
	},
}
</script>
