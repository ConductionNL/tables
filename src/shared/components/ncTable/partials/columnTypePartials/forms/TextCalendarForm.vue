<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row space-T">
		<p class="span">
			{{ t('tables', 'Each cell points at an event or a task in a calendar. Everyone sees the item only if they can see it in Calendar; others see it as unavailable.') }}
		</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'TextCalendarForm',

	props: {
		column: {
			type: Object,
			default: null,
		},
	},

	methods: {
		t,
	},
}
</script>
