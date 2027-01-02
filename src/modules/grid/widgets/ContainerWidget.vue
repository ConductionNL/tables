<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="container-widget" data-cy="containerWidget">
		<NcEmptyContent v-if="isEmpty"
			class="container-widget__empty"
			:name="editable ? t('tables', 'Add widgets to this container.') : t('tables', 'This container is empty.')"
			data-cy="containerWidgetEmpty">
			<template v-if="editable" #action>
				<NcButton variant="secondary"
					data-cy="containerWidgetAdd"
					@click="grid.addToTab(widget, null)">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('tables', 'Add widget to this container') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<GridLevel v-else :parent-key="widget.key" />
	</div>
</template>

<script>
import { computed, defineAsyncComponent } from 'vue'
import { NcButton, NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import Plus from 'vue-material-design-icons/Plus.vue'

/**
 * A group of widgets in its own grid, with an optional border. The widgets live in the grid of
 * the page with the key of this widget as their parent and no tab; the page handles every change.
 * An empty container offers to add a widget; a filled one does so from its widget menu.
 */
export default {
	name: 'ContainerWidget',
	components: {
		// Loaded later: the widgets of a container are GridWidgets, which render this widget too
		GridLevel: defineAsyncComponent(() => import('../GridLevel.vue')),
		NcButton,
		NcEmptyContent,
		Plus,
	},
	inject: {
		grid: { from: 'gridLevel' },
		widgetHeadingLevel: { default: 2 },
	},
	provide() {
		return {
			gridHeadingLevel: computed(() => this.widgetHeadingLevel),
		}
	},
	props: {
		widget: {
			type: Object,
			required: true,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		isEmpty() {
			return this.grid.shownLayout(this.widget.key, null).length === 0
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.container-widget {
	display: flex;
	flex-direction: column;
	height: 100%;

	&__empty {
		flex: 1 1 auto;
		margin: 0;
	}
}
</style>
