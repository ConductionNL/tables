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
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateRemoteUrl } from '@nextcloud/router'
import VideoOffOutline from 'vue-material-design-icons/VideoOffOutline.vue'

/**
 * The WebDAV search that finds a file by its id under the viewer's own root.
 * Files has no download URL by id, and a shared file has a different path for
 * every viewer, so the path is looked up for the person watching.
 *
 * @param {string} userId the viewer
 * @param {string} fileId the Files node id
 * @return {string} the request body
 */
function searchBody(userId, fileId) {
	return `<?xml version="1.0" encoding="UTF-8"?>
<d:searchrequest xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
	<d:basicsearch>
		<d:select><d:prop><oc:fileid/></d:prop></d:select>
		<d:from><d:scope><d:href>/files/${encodeURIComponent(userId)}</d:href><d:depth>infinity</d:depth></d:scope></d:from>
		<d:where><d:eq><d:prop><oc:fileid/></d:prop><d:literal>${fileId}</d:literal></d:eq></d:where>
	</d:basicsearch>
</d:searchrequest>`
}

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
			const userId = getCurrentUser()?.uid
			if (this.fileId === null || !userId) {
				return
			}
			this.loading = true
			try {
				const response = await axios({
					method: 'SEARCH',
					url: generateRemoteUrl('dav'),
					headers: { 'Content-Type': 'text/xml' },
					data: searchBody(userId, this.fileId),
				})
				const href = new DOMParser().parseFromString(response.data, 'application/xml')
					.getElementsByTagNameNS('DAV:', 'href')[0]?.textContent
				this.src = href ? new URL(href, window.location.origin).href : null
			} catch (e) {
				this.src = null
			} finally {
				this.loading = false
			}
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
