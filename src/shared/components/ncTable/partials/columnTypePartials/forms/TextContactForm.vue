<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row space-T">
		<p class="span">
			{{ t('tables', 'Each cell points at a contact in an address book. Everyone sees the contact only if they can see it in Contacts; others see it as unavailable. Accounts on this instance belong in a user or group column.') }}
		</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'TextContactForm',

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
