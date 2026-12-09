<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="cell-tag" :style="{ opacity: !canEditCell() ? 0.6 : 1 }">
		<div v-if="!isEditing" class="non-edit-mode" @click="handleStartEditing">
			<ul>
				<li v-for="tag in value ?? []" :key="tag.id">
					{{ tag.name }}
				</li>
			</ul>
		</div>
		<div v-else
			ref="editingContainer"
			class="edit-mode"
			tabindex="0"
			@keydown.enter.stop="saveChanges"
			@keydown.escape.stop="cancelEdit">
			<TagSelect v-model="editValues"
				:clearable="!column.mandatory"
				:disabled="localLoading || !canEditCell()"
				style="width: 100%;" />
			<div v-if="localLoading" class="loading-indicator">
				<div class="icon-loading-small icon-loading-inline" />
			</div>
		</div>
	</div>
</template>

<script>
import cellEditMixin from '../mixins/cellEditMixin.js'
import TagSelect from './TagSelect.vue'

export default {
	name: 'TableCellTag',

	components: {
		TagSelect,
	},

	mixins: [cellEditMixin],

	props: {
		column: {
			type: Object,
			default: () => {},
		},

		rowId: {
			type: Number,
			default: null,
		},

		/** tags as cells read them, [{id, name}] */
		value: {
			type: Array,
			default: null,
		},
	},

	emits: [
		'input',
		'update:value',
	],

	data() {
		return {
			editValues: [],
			isInitialEditClick: false,
		}
	},

	watch: {
		isEditing(isEditing) {
			if (isEditing) {
				this.editValues = [...(this.value ?? [])]
				// added after this event loop, so the click that started editing does not end it
				this.$nextTick(() => {
					document.addEventListener('click', this.handleClickOutside)
				})
			} else {
				document.removeEventListener('click', this.handleClickOutside)
				this.isInitialEditClick = false
			}
		},
	},

	methods: {
		handleStartEditing(event) {
			this.isInitialEditClick = true
			this.startEditing()
			event.stopPropagation()
		},

		cancelEdit() {
			this.isEditing = false
			this.editValues = []
		},

		async saveChanges() {
			if (this.localLoading) {
				return
			}
			const tags = this.editValues
			const success = await this.updateCellValue(tags.map(tag => tag.id))
			if (success) {
				this.$emit('input', tags)
				this.$emit('update:value', tags)
				this.isEditing = false
			} else {
				this.cancelEdit()
			}
			this.localLoading = false
		},

		handleClickOutside(event) {
			if (this.isInitialEditClick) {
				this.isInitialEditClick = false
				return
			}
			// the options list renders outside the container, so a click on it is not a click outside
			if (event.target.closest?.('.vs__dropdown-menu')) {
				return
			}
			if (this.$refs.editingContainer && !this.$refs.editingContainer.contains(event.target)) {
				this.saveChanges()
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.cell-tag {
	width: 100%;

	.non-edit-mode {
		cursor: pointer;
		min-height: 20px;

		ul {
			display: flex;
			flex-wrap: wrap;
			gap: 4px;
		}

		li {
			padding: 0 8px;
			border-radius: var(--border-radius-pill);
			background-color: var(--color-primary-element-light);
			color: var(--color-primary-element-light-text);
		}
	}

	.edit-mode {
		position: relative;

		.loading-indicator {
			position: absolute;
			inset-inline-end: 8px;
			top: 50%;
			transform: translateY(-50%);
		}
	}
}
</style>
