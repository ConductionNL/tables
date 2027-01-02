<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- GridStack reads its drag handle once, so the canvas is made again when the mode changes -->
	<GridCanvas :key="ownView ? 'own-view' : 'builder'"
		:layout="layout"
		:editable="arrangeable"
		:frameless-ids="framelessIds"
		:show-narrow-hint="!ownView"
		:drag-handle="ownView ? '.grid-widget__header' : ''"
		@layout-change="onLayoutChange">
		<template #widget="{ item, narrow }">
			<GridWidget :widget="grid.widgetsByKey()[item.widgetId]"
				:nodes="grid.nodes()"
				:start-page-content="grid.startPageContent()"
				:layout-item="item"
				:editable="grid.editable()"
				:hideable="parentKey === null && grid.hideable()"
				:arrangeable="!narrow"
				@configure="grid.configure"
				@add="widget => grid.addToTab(widget, null)"
				@remove="grid.remove"
				@move="(widget, change) => grid.editable() ? grid.move(widget, change) : grid.moveForUser(widget, change)"
				@hide="grid.hide" />
		</template>
	</GridCanvas>
</template>

<script>
import GridCanvas from './GridCanvas.vue'
import GridWidget from './GridWidget.vue'
import { WIDGET_TYPE_CONTAINER } from './widgetRegistry.js'

/**
 * One level of the grid of a page: the widgets on the page itself, or those in one tab of a
 * tabs widget. The page provides the grid and handles every change to it.
 */
export default {
	name: 'GridLevel',
	components: {
		GridCanvas,
		GridWidget,
	},
	inject: {
		grid: { from: 'gridLevel' },
	},
	props: {
		// The key of the tabs widget whose tab this is; null for the page itself
		parentKey: {
			type: String,
			default: null,
		},
		// The key of the tab
		tab: {
			type: String,
			default: null,
		},
	},
	computed: {
		layout() {
			return this.grid.shownLayout(this.parentKey, this.tab)
		},
		// A container's border setting switches its card's own frame, so no second frame is drawn inside it
		framelessIds() {
			const widgets = this.grid.widgetsByKey()
			return this.layout
				.filter(item => widgets[item.widgetId]?.type === WIDGET_TYPE_CONTAINER && widgets[item.widgetId]?.settings?.border === 'none')
				.map(item => item.widgetId)
		},
		// Outside edit mode a user arranges the page itself in their own view; tabs keep the builder's layout
		ownView() {
			return !this.grid.editable() && this.parentKey === null && this.grid.hideable()
		},
		arrangeable() {
			return this.grid.editable() || this.ownView
		},
	},
	methods: {
		onLayoutChange(layout) {
			if (this.grid.editable()) {
				this.grid.changeLayout(layout)
			} else if (this.ownView) {
				this.grid.changeUserLayout(layout)
			}
		},
	},
}
</script>
