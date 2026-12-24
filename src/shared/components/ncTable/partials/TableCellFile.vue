<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-file">
		<a v-if="value"
			:href="fileUrl"
			class="cell-file__link"
			:title="value.name">
			{{ value.name }}
		</a>
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'

export default {
	name: 'TableCellFile',

	props: {
		column: {
			type: Object,
			default: () => {},
		},

		rowId: {
			type: Number,
			default: null,
		},

		/** the file as cells read it, { id, name, mimetype }, or null */
		value: {
			type: Object,
			default: null,
		},
	},

	computed: {
		fileUrl() {
			return generateUrl('/f/{id}', { id: this.value.id })
		},
	},
}
</script>

<style lang="scss" scoped>
.cell-file__link {
	display: block;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	text-decoration: underline;
}
</style>
