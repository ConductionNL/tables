<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="map-widget" data-cy="mapWidget">
		<NcEmptyContent v-if="unavailable" :name="t('tables', 'This map is not available to you')" />
		<template v-else>
			<NcNoteCard v-if="!tileUrl" type="info" class="map-widget__note">
				{{ t('tables', 'No map tiles: an administrator has not set a tile server. The points are shown without a map.') }}
			</NcNoteCard>
			<div ref="map"
				class="map-widget__map"
				role="region"
				:aria-label="t('tables', 'Map')"
				data-cy="mapWidgetMap" />
			<p v-if="truncated && isGeojson" class="map-widget__hint">
				{{ t('tables', 'Showing the places of the first {count} rows.', { count: points.length }) }}
			</p>
			<p v-else-if="truncated" class="map-widget__hint">
				{{ t('tables', 'Showing the first {count} points. Zoom in to see the others.', { count: points.length }) }}
			</p>
			<details class="map-widget__list">
				<summary>{{ n('tables', '{count} point', '{count} points', points.length, { count: points.length }) }}</summary>
				<ul>
					<li v-for="point in points" :key="point.id">
						<NcButton variant="tertiary" data-cy="mapWidgetPoint" @click="open(point.row)">
							{{ point.title }}
						</NcButton>
					</li>
				</ul>
			</details>
		</template>
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcNoteCard } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { loadState } from '@nextcloud/initial-state'
import { fetchRowsPage } from '../../../shared/api/rowsListing.js'
import { areaFilter, fetchColumns, openRow, pointsOf, shapesOf, tooltipOf } from './listWidget.js'
import { rowChangesOf } from './rowChanges.js'

const MAX_POINTS = 500

/**
 * The rows of a table or view as points on a map, from a latitude and a longitude number
 * column. The points of the visible area are read from the rows listing, at most 500 at a
 * time. Tiles come from the tile server the admin set, and from nowhere without one. The
 * points are also listed as buttons, for keyboard and screen reader users.
 */
export default {
	name: 'MapWidget',
	components: { NcButton, NcEmptyContent, NcNoteCard },
	inject: {
		// The detail page route of a row, when the application has one for its table
		tablesRowLink: { default: null },
	},
	props: {
		target: {
			type: Object,
			default: null,
		},
		settings: {
			type: Object,
			required: true,
		},
	},
	data() {
		return {
			columns: [],
			points: [],
			truncated: false,
			unavailable: false,
			tileUrl: loadState('tables', 'mapTileUrl', ''),
			request: 0,
		}
	},
	computed: {
		sourceKey() {
			return JSON.stringify([this.target, this.settings, rowChangesOf(this.target)])
		},
		isGeojson() {
			return this.settings.geometry === 'geojson'
		},
	},
	watch: {
		// Compared as text, so a new but equal target or settings object asks the server nothing
		sourceKey: 'reload',
	},
	async mounted() {
		const [{ default: L }] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.css')])
		this.L = L
		this.map = L.map(this.$refs.map, { worldCopyJump: true }).setView([52.1, 5.3], 7)
		if (this.tileUrl) {
			L.tileLayer(this.tileUrl, { maxZoom: 19 }).addTo(this.map)
		}
		this.layer = L.featureGroup().addTo(this.map)
		this.map.on('moveend', () => this.loadArea())
		this.resizeObserver = new ResizeObserver(() => this.map?.invalidateSize())
		this.resizeObserver.observe(this.$refs.map)
		await this.reload()
	},
	beforeUnmount() {
		this.resizeObserver?.disconnect()
		this.map?.remove()
	},
	methods: {
		t,
		n,
		async reload() {
			if (!this.target || !this.map) {
				this.unavailable = !this.target
				return
			}
			try {
				this.columns = await fetchColumns(this.target)
				this.unavailable = false
			} catch (e) {
				this.unavailable = true
				return
			}
			await this.load(null)
			if (this.points.length > 0) {
				this.fitting = true
				this.map.fitBounds(this.isGeojson ? this.layer.getBounds() : this.points.map(point => [point.lat, point.lng]), { padding: [24, 24], maxZoom: 15 })
			}
		},
		loadArea() {
			// a json column cannot be filtered on the server, so a GeoJSON map keeps its first load
			if (this.isGeojson) {
				return
			}
			if (this.fitting) {
				this.fitting = false
				return
			}
			const bounds = this.map.getBounds()
			return this.load({ south: bounds.getSouth(), west: bounds.getWest(), north: bounds.getNorth(), east: bounds.getEast() })
		},
		async load(area) {
			const request = ++this.request
			const filter = area && !this.isGeojson ? areaFilter(area, this.settings.latitudeField, this.settings.longitudeField) : null
			try {
				const result = await fetchRowsPage(this.target, { page: 1, limit: MAX_POINTS, filter })
				if (request !== this.request) {
					return
				}
				this.points = this.isGeojson ? shapesOf(result.rows, this.columns, this.settings) : pointsOf(result.rows, this.columns, this.settings)
				this.truncated = result.total > result.rows.length
				this.draw()
			} catch (e) {
				if (request === this.request) {
					this.unavailable = true
				}
			}
		},
		draw() {
			this.layer.clearLayers()
			const style = { radius: 7, weight: 2, color: 'var(--color-primary-element)', fillOpacity: 0.6 }
			for (const point of this.points) {
				const marker = this.isGeojson
					? this.L.geoJSON(point.geojson, { style, pointToLayer: (feature, latlng) => this.L.circleMarker(latlng, style) })
					: this.L.circleMarker([point.lat, point.lng], style)
				marker.bindTooltip(tooltipOf(point.title))
				marker.on('click', () => this.open(point.row))
				marker.addTo(this.layer)
			}
		},
		open(row) {
			openRow(this.$router, this.$route, this.target, row, this.columns, this.tablesRowLink)
		},
	},
}
</script>

<style lang="scss" scoped>
.map-widget {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	height: 100%;
	min-width: 0;
	overflow-y: auto;

	&__note {
		margin: 0;
	}

	&__map {
		flex: 1 1 auto;
		min-height: 200px;
		// the map sits under the page's menus and dialogs
		z-index: 0;
		background-color: var(--color-background-dark);
		border-radius: var(--border-radius);
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}

	&__list ul {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
	}
}
</style>
