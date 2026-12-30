<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="header-widget" :class="['header-widget--' + color, { 'header-widget--image': backgroundSrc }]" :style="style">
		<img v-if="backgroundSrc"
			class="header-widget__background"
			:src="backgroundSrc"
			alt=""
			@error="failedImage = backgroundImage">
		<component :is="'h' + widgetHeadingLevel" v-if="settings.heading || editable" class="header-widget__title">
			{{ settings.heading || t('tables', 'Untitled header') }}
		</component>
		<p v-if="settings.subheading" class="header-widget__subtitle">
			{{ settings.subheading }}
		</p>
		<div v-if="link" class="header-widget__action">
			<NcButton :href="link.href" variant="primary">
				{{ link.label }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import { NcButton } from '@nextcloud/vue'
import { generateUrl } from '@nextcloud/router'

// The server accepts only these; checked again here so a stored value can never run script
const LINK_PATTERN = /^(https?:\/\/\S+|\/(?!\/)\S*)$/i

// A path in Files, as the server stores it
const FILE_PATH_PATTERN = /^(?!.*\/\.\.?(\/|$))(?!.*[\p{Cc}\\])\/.*$/u

// Start and end follow the reading direction
const TEXT_ALIGN = ['start', 'center', 'end']
// Color pairs of the theme, so the text stays readable in light, dark and high contrast
const COLORS = ['primary', 'neutral', 'success', 'warning', 'error']

export default {
	name: 'HeaderWidget',
	components: {
		NcButton,
	},
	inject: {
		widgetHeadingLevel: { default: 2 },
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		// Placeholders that prompt for content only show while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
	},
	data() {
		return {
			// The image that did not load; the header shows without it, for example for a reader who cannot open the file
			failedImage: null,
		}
	},
	computed: {
		style() {
			return {
				textAlign: TEXT_ALIGN.includes(this.settings.textAlign) ? this.settings.textAlign : 'start',
			}
		},
		// The call to action, when it has both a label and a safe address; a path is inside this Nextcloud
		link() {
			const label = String(this.settings.linkLabel ?? '').trim()
			const url = String(this.settings.linkUrl ?? '').trim()
			if (label === '' || !LINK_PATTERN.test(url)) {
				return null
			}
			return { label, href: url.startsWith('/') ? generateUrl(url) : url }
		},
		backgroundImage() {
			return String(this.settings.backgroundImage ?? '').trim()
		},
		// The preview of the image as the viewer's own file; a reader without access to it gets none
		backgroundSrc() {
			const path = this.backgroundImage
			if (path === '' || path === this.failedImage || !FILE_PATH_PATTERN.test(path)) {
				return null
			}
			return generateUrl('/core/preview.png?file={file}&x=1280&y=640&a=1', { file: path })
		},
		color() {
			return COLORS.includes(this.settings.color) ? this.settings.color : 'primary'
		},
	},
}
</script>

<style lang="scss" scoped>
.header-widget {
	display: flex;
	flex-direction: column;
	justify-content: center;
	height: 100%;
	padding: calc(4 * var(--default-grid-baseline)) calc(5 * var(--default-grid-baseline));
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);

	&--neutral {
		background-color: var(--color-background-dark);
		color: var(--color-main-text);
	}

	// A tint of the status color with the main text, as note cards do
	@each $status in success, warning, error {
		&--#{$status} {
			background-color: color-mix(in srgb, var(--color-#{$status}) 15%, var(--color-main-background));
			color: var(--color-main-text);
			border-inline-start: 4px solid var(--color-#{$status});
		}
	}

	// The image sits behind the text, faded into the color pair so the text stays readable
	&--image {
		position: relative;
		overflow: hidden;

		> :not(.header-widget__background) {
			position: relative;
		}
	}

	&__background {
		position: absolute;
		inset: 0;
		width: 100%;
		height: 100%;
		object-fit: cover;
		opacity: 0.3;
		pointer-events: none;
	}

	&__action {
		margin-top: calc(2 * var(--default-grid-baseline));
	}

	&__title {
		margin: 0;
		// Core styles give headings the main text color, which is not the text color of every pair
		color: inherit;
	}

	&__subtitle {
		margin: var(--default-grid-baseline) 0 0;
	}
}
</style>
