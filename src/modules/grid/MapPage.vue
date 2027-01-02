<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="map-page" data-cy="mapPage">
		<div v-if="canEdit" class="map-page__editor">
			<NcSelect v-model="source"
				class="map-page__field"
				:input-label="t('tables', 'Table or view')"
				:options="sourceOptions"
				label="label"
				:clearable="false"
				data-cy="mapPageSource" />
			<NcRadioGroup v-model="geometry" :label="t('tables', 'Where the places come from')">
				<NcRadioGroupButton :label="t('tables', 'Latitude and longitude')" value="points" />
				<NcRadioGroupButton :label="t('tables', 'GeoJSON')" value="geojson" />
			</NcRadioGroup>
			<template v-if="geometry === 'geojson'">
				<NcTextField v-model="geojsonField" :label="t('tables', 'GeoJSON column')" :helper-text="t('tables', 'Technical name of a json column')" data-cy="mapPageGeojson" />
			</template>
			<template v-else>
				<NcTextField v-model="latitudeField" :label="t('tables', 'Latitude column')" :helper-text="t('tables', 'Technical name of a number column')" data-cy="mapPageLatitude" />
				<NcTextField v-model="longitudeField" :label="t('tables', 'Longitude column')" :helper-text="t('tables', 'Technical name of a number column')" data-cy="mapPageLongitude" />
			</template>
			<NcTextField v-model="titleField" :label="t('tables', 'Title column')" :helper-text="t('tables', 'Technical name. Empty uses the first column.')" />
			<NcButton variant="primary" :disabled="saving || !complete" data-cy="mapPageSave" @click="save">
				{{ t('tables', 'Save') }}
			</NcButton>
		</div>
		<NcEmptyContent v-if="!configured"
			:name="t('tables', 'No map configured')"
			:description="canEdit ? t('tables', 'Choose a table or view and the columns that hold the places.') : t('tables', 'This page shows a map once a table or view is chosen.')" />
		<MapWidget v-else
			:key="mapKey"
			class="map-page__map"
			:target="target"
			:settings="page.config.map" />
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextField } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions, mapState } from 'pinia'
import MapWidget from './widgets/MapWidget.vue'
import { applicationNodeOptions, mapConfig, widgetTarget } from './gridLayout.js'
import { useTablesStore } from '../../store/store.js'

/**
 * A page that shows one table or view on a map, full height. It draws the map widget with
 * the source and settings kept in the page config, and a manager edits both above it.
 */
export default {
	name: 'MapPage',

	components: { MapWidget, NcButton, NcEmptyContent, NcRadioGroup, NcRadioGroupButton, NcSelect, NcTextField },

	props: {
		page: { type: Object, required: true },
		context: { type: Object, required: true },
		canEdit: { type: Boolean, default: false },
	},

	emits: ['saved'],

	data() {
		const map = this.page.config?.map ?? {}
		return {
			saving: false,
			source: null,
			geometry: map.geometry ?? 'points',
			latitudeField: map.latitudeField ?? '',
			longitudeField: map.longitudeField ?? '',
			geojsonField: map.geojsonField ?? '',
			titleField: map.titleField ?? '',
		}
	},

	computed: {
		...mapState(useTablesStore, ['tables', 'views']),
		nodeRelId() {
			return this.page.config?.nodeRelId ?? null
		},
		configured() {
			return this.nodeRelId !== null && Object.keys(this.page.config?.map ?? {}).length > 0
		},
		target() {
			return widgetTarget({ nodeRelId: this.nodeRelId }, this.context.nodes)
		},
		mapKey() {
			return this.page.id + ':' + this.page.version
		},
		sourceOptions() {
			return applicationNodeOptions(this.context.nodes, this.tables, this.views)
		},
		complete() {
			if (this.source === null) {
				return false
			}
			return this.geometry === 'geojson' ? this.geojsonField.trim() !== '' : this.latitudeField.trim() !== '' && this.longitudeField.trim() !== ''
		},
	},

	watch: {
		sourceOptions: {
			immediate: true,
			handler(options) {
				if (this.source === null && this.nodeRelId !== null) {
					this.source = options.find(option => option.id === this.nodeRelId) ?? null
				}
			},
		},
	},

	methods: {
		t,
		...mapActions(useTablesStore, ['updateContextPage']),

		async save() {
			this.saving = true
			const page = await this.updateContextPage({
				contextId: this.context.id,
				pageId: this.page.id,
				data: {
					config: mapConfig(this.source?.id ?? null, this),
					version: this.page.version,
				},
			})
			this.saving = false
			if (page) {
				this.$emit('saved', page)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.map-page {
	padding: calc(var(--default-grid-baseline) * 4);

	&__editor {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: calc(var(--default-grid-baseline) * 2);
		max-width: 420px;
		margin-block-end: calc(var(--default-grid-baseline) * 4);
	}

	&__field {
		width: 100%;
	}

	&__map {
		min-height: 60vh;
	}
}
</style>
