<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="video-widget" data-cy="videoWidget">
		<video v-if="src && !failed"
			class="video-widget__video"
			:src="src"
			:aria-label="settings.description || null"
			controls
			preload="metadata"
			data-cy="videoWidgetVideo"
			@error="failed = true" />
		<NcEmptyContent v-else-if="!loading"
			class="video-widget__empty"
			:name="t('tables', 'Video not available')"
			:description="t('tables', 'The file was removed, or you cannot see it.')"
			data-cy="videoWidgetEmpty">
			<template #icon>
				<VideoOffOutline :size="20" />
			</template>
		</NcEmptyContent>
		<p v-if="settings.description && src && !failed" class="video-widget__description">
			{{ settings.description }}
		</p>
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import VideoOffOutline from 'vue-material-design-icons/VideoOffOutline.vue'
import { loadLatest } from './latestLoad.js'
import { findOwnFile } from './ownFile.js'

/**
 * A video from Files, played from the viewer's own WebDAV path. A file the
 * viewer cannot read is not found by the search, so it shows the empty state.
 */
export default {
	name: 'VideoWidget',
	components: {
		NcEmptyContent,
		VideoOffOutline,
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
			src: null,
			loading: false,
			failed: false,
			request: 0,
		}
	},
	computed: {
		fileId() {
			const id = String(this.settings.file ?? '')
			return /^[1-9][0-9]*$/.test(id) ? id : null
		},
	},
	watch: {
		fileId: {
			immediate: true,
			handler() {
				this.resolve()
			},
		},
	},
	methods: {
		async resolve() {
			this.src = null
			this.failed = false
			const request = ++this.request
			if (this.fileId === null) {
				this.loading = false
				return
			}
			this.loading = true
			await loadLatest(
				() => request === this.request,
				() => [findOwnFile(this.fileId)],
				({ results }) => {
					this.src = results?.[0]?.url ?? null
					this.loading = false
				},
			)
		},
	},
}
</script>

<style lang="scss" scoped>
.video-widget {
	height: 100%;
	min-height: 0;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;

	&__video {
		display: block;
		width: 100%;
		min-height: 0;
		flex: 1 1 auto;
		max-width: 100%;
		background: var(--color-background-darker);
	}

	&__description {
		margin: var(--default-grid-baseline) 0 0;
		color: var(--color-text-maxcontrast);
	}

	&__empty {
		margin: 0;
		padding: calc(2 * var(--default-grid-baseline));
	}
}
</style>
