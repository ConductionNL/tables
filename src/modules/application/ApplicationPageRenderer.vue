<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<component :is="pageComponent"
		v-if="pageComponent"
		ref="page"
		v-bind="$attrs"
		:page="page" />
	<NcEmptyContent v-else
		:name="t('tables', 'This page type cannot be shown')"
		:description="t('tables', 'Page type: {type}', { type: pageType })"
		data-cy="application-unknown-page-type" />
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import GridPage from '../grid/GridPage.vue'
import { PAGE_TYPE_DETAIL, PAGE_TYPE_GRID, PAGE_TYPE_START } from '../grid/gridLayout.js'
import { pageTypeOf } from './applicationShell.js'
import FeaturesRoadmapPage from './FeaturesRoadmapPage.vue'
import { PAGE_TYPE_ROADMAP } from './featuresRoadmap.js'

/**
 * The component that renders each page type. A page type that lands later adds its entry here.
 */
const PAGE_COMPONENTS = Object.freeze({
	[PAGE_TYPE_GRID]: GridPage,
	[PAGE_TYPE_START]: GridPage,
	// A detail page holds widgets on the row it opens
	[PAGE_TYPE_DETAIL]: GridPage,
	[PAGE_TYPE_ROADMAP]: FeaturesRoadmapPage,
})

export default {
	name: 'ApplicationPageRenderer',

	components: {
		NcEmptyContent,
	},

	inheritAttrs: false,

	props: {
		page: {
			type: Object,
			required: true,
		},
	},

	computed: {
		pageType() {
			return pageTypeOf(this.page)
		},
		pageComponent() {
			return PAGE_COMPONENTS[this.pageType] ?? null
		},
	},

	methods: {
		t,
		focusPageActions() {
			this.$refs.page?.focusPageActions?.()
		},
	},
}
</script>
