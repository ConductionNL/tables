<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard type="info" class="tag-form">
		{{ t('tables', 'Cells hold the tags of this Nextcloud. Who may use and create tags is set by the administrator.') }}
	</NcNoteCard>
</template>

<script>
import { NcNoteCard } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'TagForm',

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
.tag-form {
	width: 100%;
}
</style>
