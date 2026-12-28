<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="location-widget" data-cy="locationWidget">
		<p v-if="!target" class="location-widget__empty">
			{{ editable ? t('tables', 'Shows where the row a detail page is open on is') : t('tables', 'No row to show') }}
		</p>
		<NcLoadingIcon v-else-if="loading" :size="32" class="location-widget__loading" />
		<p v-else-if="point === null && !editing" class="location-widget__empty" data-cy="locationWidgetNoPoint">
			{{ t('tables', 'This row has no location') }}
		</p>
		<dl v-else-if="!editing" class="location-widget__point" data-cy="locationWidgetPoint">
			<div>
				<dt>{{ t('tables', 'Latitude') }}</dt>
				<dd>{{ point.latitude }}</dd>
			</div>
			<div>
				<dt>{{ t('tables', 'Longitude') }}</dt>
				<dd>{{ point.longitude }}</dd>
			</div>
		</dl>
		<form v-if="editing" class="location-widget__form" data-cy="locationWidgetForm" @submit.prevent="save">
			<div v-if="addressSearchEnabled" class="location-widget__search">
				<NcTextField v-model="address"
					:label="t('tables', 'Address')"
					:helper-text="searchMessage"
					:error="searchFailed"
					data-cy="locationWidgetAddress"
					@keydown.enter.prevent="searchAddress" />
				<NcButton :disabled="searching || address.trim() === ''" data-cy="locationWidgetSearch" @click="searchAddress">
					{{ t('tables', 'Search address') }}
				</NcButton>
				<ul v-if="places.length > 0" class="location-widget__places" data-cy="locationWidgetPlaces">
					<li v-for="(place, index) in places" :key="index">
						<NcButton variant="tertiary" wide @click="choosePlace(place)">
							{{ place.label || place.latitude + ', ' + place.longitude }}
						</NcButton>
					</li>
				</ul>
			</div>
			<NcTextField v-model="draft.latitude"
				type="number"
				step="any"
				min="-90"
				max="90"
				:label="t('tables', 'Latitude')"
				:error="draftInvalid"
				data-cy="locationWidgetLatitude" />
			<NcTextField v-model="draft.longitude"
				type="number"
				step="any"
				min="-180"
				max="180"
				:label="t('tables', 'Longitude')"
				:error="draftInvalid"
				:helper-text="draftInvalid ? t('tables', 'Latitude lies between -90 and 90, longitude between -180 and 180') : ''"
				data-cy="locationWidgetLongitude" />
			<div class="location-widget__actions">
				<NcButton type="submit" variant="primary" :disabled="draftInvalid || saving" data-cy="locationWidgetSave">
					{{ t('tables', 'Save location') }}
				</NcButton>
				<NcButton :disabled="saving" @click="editing = false">
					{{ t('tables', 'Cancel') }}
				</NcButton>
			</div>
		</form>
		<NcButton v-else-if="row && canUpdate"
			class="location-widget__edit"
			data-cy="locationWidgetEdit"
			@click="startEditing">
			{{ point === null ? t('tables', 'Set location') : t('tables', 'Change location') }}
		</NcButton>
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { generateOcsUrl } from '@nextcloud/router'
import { mapActions, mapState } from 'pinia'
import { useDataStore } from '../../../store/data.js'
import { useTablesStore } from '../../../store/store.js'
import permissionsMixin from '../../../shared/components/ncTable/mixins/permissionsMixin.js'
import { NODE_TYPE_TABLE, PERMISSION_UPDATE } from '../../../shared/constants.ts'

/**
 * A coordinate as a number, or null when it is empty or beyond the limit either way.
 *
 * @param {string|number} value The typed value
 * @param {number} limit 90 for a latitude, 180 for a longitude
 * @return {number|null}
 */
function toCoordinate(value, limit) {
	if (value === '' || value === null || value === undefined) {
		return null
	}
	const number = Number(value)
	return Number.isFinite(number) && Math.abs(number) <= limit ? number : null
}

/**
 * Where the row a detail page is open on is, from two number columns of its table. Without a
 * tile server chosen by an admin it shows the coordinates and loads no map tiles.
 */
export default {
	name: 'LocationWidget',
	components: {
		NcButton,
		NcLoadingIcon,
		NcTextField,
	},
	mixins: [permissionsMixin],
	inject: {
		gridDetailRow: { default: () => () => null },
		gridLevel: { default: () => ({ nodes: () => ({}) }) },
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			loading: false,
			row: null,
			editing: false,
			saving: false,
			draft: { latitude: '', longitude: '' },
			address: '',
			places: [],
			searching: false,
			searchMessage: '',
			searchFailed: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['getTable']),
		// The application's node for the table grants update, or the reader may update rows in the table itself
		canUpdate() {
			const tableId = this.target?.tableId
			if (!tableId) {
				return false
			}
			const node = Object.values(this.gridLevel.nodes() ?? {})
				.find(candidate => parseInt(candidate.node_type) === NODE_TYPE_TABLE && parseInt(candidate.node_id) === parseInt(tableId))
			if (node && (parseInt(node.permissions) & PERMISSION_UPDATE) !== 0) {
				return true
			}
			return this.canUpdateData(this.getTable(tableId))
		},
		// An admin turns the address search on, because it sends the typed address to a third party
		addressSearchEnabled() {
			return (getCapabilities()?.tables?.features ?? []).includes('address-search')
		},
		draftInvalid() {
			return toCoordinate(this.draft.latitude, 90) === null || toCoordinate(this.draft.longitude, 180) === null
		},
		target() {
			return this.gridDetailRow()
		},
		targetKey() {
			return this.target ? this.target.tableId + ':' + this.target.rowId : null
		},
		// The row's point, or null while either coordinate is missing or out of range
		point() {
			const value = columnId => this.row?.data?.find(cell => String(cell.columnId) === String(columnId))?.value
			const latitude = Number(value(this.settings.latitudeColumn))
			const longitude = Number(value(this.settings.longitudeColumn))
			const isSet = id => value(id) !== undefined && value(id) !== null && value(id) !== ''
			if (!isSet(this.settings.latitudeColumn) || !isSet(this.settings.longitudeColumn)
				|| Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
				return null
			}
			return { latitude, longitude }
		},
	},
	watch: {
		targetKey: {
			immediate: true,
			handler() {
				this.load()
			},
		},
	},
	methods: {
		t,
		...mapActions(useDataStore, ['loadRowFromBE', 'updateRow']),
		startEditing() {
			this.address = ''
			this.places = []
			this.searchMessage = ''
			this.searchFailed = false
			this.draft = {
				latitude: this.point ? String(this.point.latitude) : '',
				longitude: this.point ? String(this.point.longitude) : '',
			}
			this.editing = true
		},
		async searchAddress() {
			if (this.searching || this.address.trim() === '') {
				return
			}
			this.searching = true
			this.searchFailed = false
			this.searchMessage = ''
			try {
				const response = await axios.get(generateOcsUrl('apps/tables/api/2/address-search'), { params: { address: this.address } })
				this.places = response.data.ocs.data
				if (this.places.length === 0) {
					this.searchMessage = t('tables', 'No place found for this address')
				}
			} catch (e) {
				this.places = []
				this.searchFailed = true
				this.searchMessage = e?.response?.data?.ocs?.data?.message ?? t('tables', 'The address search is not available')
			}
			this.searching = false
		},
		choosePlace(place) {
			this.draft = { latitude: String(place.latitude), longitude: String(place.longitude) }
			this.places = []
		},
		async save() {
			if (this.draftInvalid || !this.target) {
				return
			}
			const target = this.target
			this.saving = true
			const saved = await this.updateRow({
				id: target.rowId,
				isView: false,
				elementId: target.tableId,
				data: [
					{ columnId: this.settings.latitudeColumn, value: toCoordinate(this.draft.latitude, 90) },
					{ columnId: this.settings.longitudeColumn, value: toCoordinate(this.draft.longitude, 180) },
				],
			})
			this.saving = false
			if (saved) {
				this.editing = false
				await this.load()
			}
		},
		async load() {
			const target = this.target
			if (!target) {
				this.row = null
				return
			}
			const key = this.targetKey
			this.loading = true
			const row = await this.loadRowFromBE(target)
			if (key === this.targetKey) {
				this.row = row
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.location-widget {
	height: 100%;
	overflow: auto;
	padding: calc(3 * var(--default-grid-baseline));

	&__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}

	&__empty, dt {
		color: var(--color-text-maxcontrast);
	}

	&__point {
		display: grid;
		gap: calc(2 * var(--default-grid-baseline));
		margin: 0;
	}

	dd {
		margin: 0;
	}

	&__form {
		display: grid;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__search {
		display: grid;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__places {
		list-style: none;
		margin: 0;
		padding: 0;
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: calc(2 * var(--default-grid-baseline));
	}

	&__edit {
		margin-top: calc(3 * var(--default-grid-baseline));
	}
}
</style>
