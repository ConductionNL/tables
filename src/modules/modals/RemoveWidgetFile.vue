<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('tables', 'Remove file')"
		size="small"
		data-cy="removeWidgetFile"
		@closing="$emit('close')">
		<p>
			{{ t('tables', 'Remove {name} from this widget? The file itself stays in Files.', { name: fileName }, undefined, { escape: false, sanitize: false }) }}
		</p>
		<template #actions>
			<NcButton data-cy="removeWidgetFileCancel" @click="$emit('close')">
				{{ t('tables', 'Cancel') }}
			</NcButton>
			<NcButton variant="error" data-cy="removeWidgetFileConfirm" @click="$emit('confirm')">
				<template #icon>
					<Check :size="20" />
				</template>
				{{ t('tables', 'Remove') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcDialog } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import Check from 'vue-material-design-icons/Check.vue'

/**
 * Asks before a file is taken off a files widget. Only the link goes; the file stays in Files.
 */
export default {
	name: 'RemoveWidgetFile',
	components: {
		Check,
		NcButton,
		NcDialog,
	},
	props: {
		fileName: {
			type: String,
			required: true,
		},
	},
	emits: ['close', 'confirm'],
	methods: {
		t,
	},
}
</script>
