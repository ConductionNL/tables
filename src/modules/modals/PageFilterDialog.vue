<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('tables', 'Filter')"
		size="normal"
		data-cy="pageFilterDialog"
		@closing="$emit('close')">
		<slot />
	</NcDialog>
</template>

<script>
import { NcDialog } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

/**
 * The fields of a page filter in a dialog, where the page filter widget is too narrow to show them.
 */
export default {
	name: 'PageFilterDialog',
	components: { NcDialog },
	emits: ['close'],
	methods: {
		t,
	},
}
</script>
