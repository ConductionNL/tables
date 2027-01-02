<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="image-widget" data-cy="imageWidget">
		<img v-if="src && !failed"
			class="image-widget__image"
			:class="'image-widget__image--' + fit"
			:src="src"
			:alt="settings.alt ?? ''"
			loading="lazy"
			data-cy="imageWidgetImage"
			@error="failed = true">
		<NcEmptyContent v-else
			class="image-widget__empty"
			:name="t('tables', 'Image not available')"
			:description="t('tables', 'The file was removed, or you cannot see it.')"
			data-cy="imageWidgetEmpty">
			<template #icon>
				<ImageOffOutline :size="20" />
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import { generateUrl } from '@nextcloud/router'
import ImageOffOutline from 'vue-material-design-icons/ImageOffOutline.vue'

/** Longest side of the preview, in pixels. */
const PREVIEW_SIZE = 1024

/**
 * An image from Files, shown through the Files preview. The preview endpoint
 * checks that the viewer can read the file, so a file the viewer cannot see,
 * or one that was deleted, shows the empty state.
 */
export default {
	name: 'ImageWidget',
	components: {
		ImageOffOutline,
		NcEmptyContent,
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
			failed: false,
		}
	},
	computed: {
		fileId() {
			const id = String(this.settings.file ?? '')
			return /^[1-9][0-9]*$/.test(id) ? id : null
		},
		src() {
			if (this.fileId === null) {
				return null
			}
			return generateUrl('/core/preview?fileId={fileId}&x={size}&y={size}&a=1', { fileId: this.fileId, size: PREVIEW_SIZE })
		},
		fit() {
			return this.settings.fit === 'cover' ? 'cover' : 'contain'
		},
	},
	watch: {
		fileId() {
			this.failed = false
		},
	},
}
</script>

<style lang="scss" scoped>
.image-widget {
	height: 100%;
	min-height: 0;
	display: flex;
	align-items: center;
	justify-content: center;

	&__image {
		display: block;
		width: 100%;
		height: 100%;
		max-width: 100%;

		&--contain {
			object-fit: contain;
		}

		&--cover {
			object-fit: cover;
		}
	}

	&__empty {
		margin: 0;
		padding: calc(2 * var(--default-grid-baseline));
	}
}
</style>
