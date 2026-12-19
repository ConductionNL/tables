<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-json" :title="value || ''">
		<code v-if="value">{{ value }}</code>
	</div>
</template>

<script>
export default {
	name: 'TableCellJson',

	props: {
		value: {
			type: String,
			default: '',
		},
	},
}
</script>

<style scoped>
.cell-json {
	width: 100%;
	min-height: 20px;
	overflow: hidden;
	white-space: nowrap;
	text-overflow: ellipsis;
}

.cell-json code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
}
</style>
