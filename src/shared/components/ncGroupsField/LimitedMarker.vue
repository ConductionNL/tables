<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<span v-if="groups.length > 0"
		class="limited-marker"
		:title="text"
		data-cy="limitedMarker">
		<AccountGroupOutline :size="16" aria-hidden="true" />
		<span class="hidden-visually">{{ text }}</span>
	</span>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'

/**
 * Marks a menu item, page or widget that only some groups see, with the same wording as
 * the field that sets the groups. Only managers get the groups, so members never see it.
 */
export default {
	name: 'LimitedMarker',
	components: {
		AccountGroupOutline,
	},
	props: {
		groups: {
			type: Array,
			default: () => [],
		},
	},
	computed: {
		text() {
			return t('tables', 'Visible to: {groups}', { groups: this.groups.join(', ') })
		},
	},
}
</script>

<style lang="scss" scoped>
.limited-marker {
	display: inline-flex;
	align-items: center;
	color: var(--color-text-maxcontrast);
}
</style>
