<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard type="info" class="json-form">
		{{ t('tables', 'Cells hold a JSON value. The column cannot be sorted, filtered or searched; give a value you want to query its own column.') }}
	</NcNoteCard>
</template>

<script>
import { NcNoteCard } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'JsonForm',

	components: {
		NcNoteCard,
	},

	props: {
		column: {
			type: Object,
			default: null,
		},
		canSave: {
			type: Boolean,
			default: true,
		},
	},

	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.json-form {
	width: 100%;
}
</style>
