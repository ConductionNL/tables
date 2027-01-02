<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal && localRow"
		data-cy="editRowModal"
		:name="canEdit ? t('tables', 'Edit row') : t('tables', 'Row')"
		size="large"
		@closing="actionCancel">
		<div class="modal__content" @keydown="onKeydown">
			<div v-if="isActivityEnabled" class="tabs-navigation">
				<NcButton :aria-label="canEdit ? t('tables', 'Edit') : t('tables', 'Values')"
					:active="activeTabId === 'edit'"
					:variant="activeTabId === 'edit' ? 'primary' : 'secondary'"
					wide
					@click="activeTabId = 'edit'">
					<template #icon>
						<HomeIcon v-if="activeTabId === 'edit'" />
						<HomeOutlineIcon v-else />
					</template>
					{{ canEdit ? t('tables', 'Edit') : t('tables', 'Values') }}
				</NcButton>
				<NcButton :aria-label="t('tables', 'Activity')"
					:active="activeTabId === 'activity'"
					:variant="activeTabId === 'activity' ? 'primary' : 'secondary'"
					wide
					@click="activeTabId = 'activity'">
					<template #icon>
						<ActivityIcon v-if="activeTabId === 'activity'" />
						<ActivityOutlineIcon v-else />
					</template>
					{{ t('tables', 'Activity') }}
				</NcButton>
			</div>

			<dl v-if="activeTabId === 'edit' && localRow && !canEdit" class="row-values" data-cy="rowReadOnly">
				<div v-for="item in readOnlyFields" :key="item.key" class="row-values__item">
					<dt>{{ item.label }}</dt>
					<dd>{{ item.value || '–' }}</dd>
				</div>
			</dl>
			<div v-else-if="activeTabId === 'edit' && localRow" class="row">
				<div v-for="column in nonMetaColumns" :key="column.id">
					<ColumnFormComponent
						v-model:value="localRow[column.id]"
						:column="column" />
					<NcNoteCard v-if="isMandatory(column) && !isValueValidForColumn(localRow[column.id], column)"
						type="error">
						{{ t('tables', '"{columnTitle}" should not be empty', { columnTitle: column.title }) }}
					</NcNoteCard>
					<NcNoteCard v-if="localRow[column.id] && column.type === 'text-link' && !isValidUrlProtocol(localRow[column.id])"
						type="error">
						{{ t('tables', 'Invalid protocol. Allowed: {allowed}', {allowed: allowedProtocols.join(', ')}) }}
					</NcNoteCard>
					<NcNoteCard v-if="formatErrorFor(column, localRow[column.id])"
						type="error">
						{{ formatErrorFor(column, localRow[column.id]) }}
					</NcNoteCard>
				</div>
				<div class="row">
					<div class="fix-col-4 space-T" :class="{'justify-between': showDeleteButton, 'end': !showDeleteButton}">
						<div v-if="showDeleteButton">
							<NcButton v-if="!prepareDeleteRow" :aria-label="t('tables', 'Delete')" type="error" data-cy="editRowDeleteButton" @click="prepareDeleteRow = true">
								{{ t('tables', 'Delete') }}
							</NcButton>
							<NcButton v-if="prepareDeleteRow"
								data-cy="editRowDeleteConfirmButton"
								:wide="true"
								:aria-label="t('tables', 'I really want to delete this row!')"
								type="error"
								@click="actionDeleteRow">
								{{ t('tables', 'I really want to delete this row!') }}
							</NcButton>
						</div>
						<NcButton v-if="canUpdateData(element) && !localLoading" :aria-label="t('tables', 'Save')" type="primary"
							data-cy="editRowSaveButton"
							:disabled="hasEmptyMandatoryRows || hasInvalidUrlProtocol || hasInvalidFormatValues"
							@click="actionConfirm">
							{{ t('tables', 'Save') }}
						</NcButton>
						<div v-if="localLoading" class="icon-loading" style="margin-left: 20px;" />
					</div>
				</div>
			</div>

			<div v-else-if="activeTabId === 'activity'">
				<ActivityList filter="tables"
					:object-id="row.id"
					object-type="row"
					type="tables" />
			</div>
		</div>
	</NcDialog>
</template>

<script>
import { NcDialog, NcButton, NcNoteCard } from '@nextcloud/vue'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import '@nextcloud/dialogs/style.css'
import ColumnFormComponent from '../main/partials/ColumnFormComponent.vue'
import permissionsMixin from '../../shared/components/ncTable/mixins/permissionsMixin.js'
import rowHelper from '../../shared/components/ncTable/mixins/rowHelper.js'
import { isLeftOutForLinkVisitors } from '../../shared/utils/linkVisitorColumns.js'
import { mapActions } from 'pinia'
import { useTablesStore } from '../../store/store.js'
import { useDataStore } from '../../store/data.js'
import { ALLOWED_PROTOCOLS } from '../../shared/constants.ts'
import ActivityIcon from 'vue-material-design-icons/LightningBolt.vue'
import ActivityOutlineIcon from 'vue-material-design-icons/LightningBoltOutline.vue'
import HomeIcon from 'vue-material-design-icons/Home.vue'
import HomeOutlineIcon from 'vue-material-design-icons/HomeOutline.vue'
import ActivityList from '../../shared/components/ActivityList.vue'
import activityMixin from '../../shared/mixins/activityMixin.js'

export default {
	name: 'EditRow',
	components: {
		ActivityList,
		NcDialog,
		NcButton,
		ColumnFormComponent,
		NcNoteCard,
		ActivityIcon,
		ActivityOutlineIcon,
		HomeIcon,
		HomeOutlineIcon,
	},
	mixins: [permissionsMixin, rowHelper, activityMixin],
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		columns: {
			type: Array,
			default: null,
		},
		row: {
			type: Object,
			default: null,
		},
		isView: {
			type: Boolean,
			default: false,
		},
		element: {
			type: Object,
			default: null,
		},
		// The opener already added the row to the route, so closing the dialog goes back
		routePushed: {
			type: Boolean,
			default: false,
		},
	},
	emits: [
		'close',
	],
	data() {
		return {
			localRow: null,
			prepareDeleteRow: false,
			localLoading: false,
			allowedProtocols: ALLOWED_PROTOCOLS,
			activeTabId: 'edit',
			// True when opening the editor added the row to the route, so closing it goes back
			pushedRowRoute: false,
		}
	},
	computed: {
		// A user who may only read the row sees its values, not a form
		canEdit() {
			return this.canUpdateData(this.element)
		},
		// Each value as the table shows it, by the column's own text of its cell
		readOnlyFields() {
			const cells = new Map((this.row?.data ?? []).map(cell => [cell?.columnId, cell]))
			return this.nonMetaColumns.map(column => {
				const cell = cells.get(column.id)
				const empty = !cell || cell.value === null || cell.value === undefined || cell.value === ''
				const value = empty ? '' : String(typeof column.getValueString === 'function' ? column.getValueString(cell) ?? '' : cell.value)
				return { key: 'column-' + column.id, label: column.title, value }
			})
		},
		showDeleteButton() {
			return this.canDeleteData(this.element) && !this.localLoading
		},
		nonMetaColumns() {
			const isLinkShare = !!useDataStore().publicToken
			return this.columns.filter(col => col.id >= 0 && !isLeftOutForLinkVisitors(col, isLinkShare))
		},
		hasEmptyMandatoryRows() {
			return this.checkMandatoryFields(this.localRow, this.nonMetaColumns)
		},
		hasInvalidUrlProtocol() {
			return this.nonMetaColumns.some(col => col.type === 'text-link' && !this.isValidUrlProtocol(this.localRow[col.id]))
		},
		hasInvalidFormatValues() {
			return this.hasFormatErrors(this.localRow)
		},
	},
	watch: {
		row(newRow, oldRow) {
			if (newRow) {
				if (oldRow?.id === newRow.id && this.localRow !== null) {
					return
				}
				if (this.$route.path.includes('/row/')) {
					const basePath = this.$route.path.split('/row/')[0]
					this.$router.replace(basePath + '/row/' + newRow.id)
					this.pushedRowRoute = this.pushedRowRoute || this.routePushed
				} else {
					this.$router.push(this.$route.path + '/row/' + newRow.id)
					this.pushedRowRoute = true
				}
				this.setActiveRowId(null)
				this.loadValues()
			}
		},
	},
	mounted() {
		this.loadValues()
	},
	methods: {
		...mapActions(useDataStore, ['updateRow', 'removeRow', 'updatePublicRow', 'removePublicRow']),
		...mapActions(useTablesStore, ['setActiveRowId']),
		t,
		loadValues() {
			if (this.row) {
				const tmp = {}
				this.row.data.forEach(item => {
					tmp[item.columnId] = item.value
				})

				// Ensure all columns have entries, even if missing from row data
				this.columns.forEach(column => {
					if (!(column.id in tmp)) {
						// For usergroup columns, initialize as empty array
						if (column.type === 'usergroup') {
							tmp[column.id] = []
						} else {
							tmp[column.id] = null
						}
					}
				})

				this.localRow = { ...tmp }
			}
		},
		actionCancel() {
			// Remove the row path from URL if it exists. An application page's row route that the
			// editor did not add itself, such as a detail page, is the page the user is on: stay there.
			const ownRowRoute = this.pushedRowRoute || this.$route?.name !== 'contextPageRow'
			this.pushedRowRoute = false
			if (this.$router && this.$route.path.includes('/row/') && ownRowRoute) {
				this.$router.back()
			}
			this.reset()
			this.$emit('close')
		},
		async actionConfirm() {
			const rowData = this.buildRowData()
			this.localLoading = true
			const success = await this.sendRowToBE(rowData)
			this.localLoading = false
			// If the row was not created, we don't want to close the modal
			if (!success) {
				return
			}
			this.actionCancel()
		},
		buildRowData() {
			const data = []
			for (const [key, value] of Object.entries(this.localRow)) {
				data.push({
					columnId: key,
					value: value ?? '',
				})
			}

			return data
		},
		async sendRowToBE(data) {
			await this.loadStore()

			const token = useDataStore().publicToken
			if (token) {
				return await this.updatePublicRow({ token, rowId: this.row.id, data })
			}

			return await this.updateRow({
				id: this.row.id,
				isView: this.isView,
				elementId: this.element.id,
				data,
			})
		},
		reset() {
			this.localRow = {}
			this.dataLoaded = false
			this.prepareDeleteRow = false
		},
		actionDeleteRow() {
			this.deleteRowAtBE(this.row.id)
		},
		async deleteRowAtBE(rowId) {
			await this.loadStore()

			this.localLoading = true
			const token = useDataStore().publicToken
			const res = token
				? await this.removePublicRow({ token, rowId })
				: await this.removeRow({ rowId, isView: this.isView, elementId: this.element.id })
			if (!res) {
				showError(t('tables', 'Could not delete row.'))
			}
			this.localLoading = false
			this.actionCancel()
		},
		async loadStore() {
			if (this.tablesStore) { return }

			const { default: store } = await import('../../store/store.js')
			this.tablesStore = store
		},
		onKeydown(event) {
			if (event.key === 'Enter' && event.ctrlKey) {
				this.actionConfirm()
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.row-values {
	display: grid;
	gap: calc(2 * var(--default-grid-baseline));

	dt {
		color: var(--color-text-maxcontrast);
	}

	dd {
		margin: 0;
		overflow-wrap: anywhere;
	}
}

.modal__content {
	padding: 20px;

	:where(.row .space-T, .row.space-T) {
		padding-top: 20px;
	}

	:where([class*='fix-col-']) {
		display: flex;
	}

	:where(.slot) {
		align-items: baseline;
	}

	:where(.end) {
		justify-content: end;
	}

	:where(.justify-between) {
		justify-content: space-between;
	}

	:where(.slot.fix-col-2) {
		min-width: 50%;
	}

	:where(.fix-col-1.end) {
		display: flex;
		justify-content: flex-end;
	}

	:where(.fix-col-3) {
		display: inline-block;
	}

	:where(.slot.fix-col-4 input, .slot.fix-col-4 .row) {
		min-width: 100% !important;
	}

	:deep(.vs__search) {
		min-width: 0 !important;
	}

	:deep(.vs__selected .name-parts) {
		display: block !important;
		max-width: 100% !important;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
}

.tabs-navigation {
	display: flex;
	gap: 12px;
	margin-bottom: 20px;
}
</style>
