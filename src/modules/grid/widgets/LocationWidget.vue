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
		<p v-else-if="point === null" class="location-widget__empty" data-cy="locationWidgetNoPoint">
			{{ t('tables', 'This row has no location') }}
		</p>
		<dl v-else class="location-widget__point" data-cy="locationWidgetPoint">
			<div>
				<dt>{{ t('tables', 'Latitude') }}</dt>
				<dd>{{ point.latitude }}</dd>
			</div>
			<div>
				<dt>{{ t('tables', 'Longitude') }}</dt>
				<dd>{{ point.longitude }}</dd>
			</div>
		</dl>
	</div>
</template>

<script>
import { NcLoadingIcon } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions } from 'pinia'
import { useDataStore } from '../../../store/data.js'

/**
 * Where the row a detail page is open on is, from two number columns of its table. Without a
 * tile server chosen by an admin it shows the coordinates and loads no map tiles.
 */
export default {
	name: 'LocationWidget',
	components: {
		NcLoadingIcon,
	},
	inject: {
		gridDetailRow: { default: () => () => null },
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
		}
	},
	computed: {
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
		...mapActions(useDataStore, ['loadRowFromBE']),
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
}
</style>
