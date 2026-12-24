<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="container-widget"
		:class="{ 'container-widget--border': settings.border !== 'none' }"
		data-cy="containerWidget">
		<p v-if="isEmpty" class="container-widget__empty" data-cy="containerWidgetEmpty">
			{{ editable ? t('tables', 'Add widgets to this container.') : t('tables', 'This container is empty.') }}
		</p>
		<GridLevel v-if="editable || !isEmpty" :parent-key="widget.key" />
		<NcButton v-if="editable"
			variant="secondary"
			class="container-widget__add"
			data-cy="containerWidgetAdd"
			@click="grid.addToTab(widget, null)">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('tables', 'Add widget to this container') }}
		</NcButton>
	</div>
</template>

<script>
import { computed, defineAsyncComponent } from 'vue'
import { NcButton } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'

/**
 * A group of widgets in its own grid, with an optional border. The widgets live in the grid of
 * the page with the key of this widget as their parent and no tab; the page handles every change.
 */
export default {
	name: 'ContainerWidget',
	components: {
		// Loaded later: the widgets of a container are GridWidgets, which render this widget too
		GridLevel: defineAsyncComponent(() => import('../GridLevel.vue')),
		NcButton,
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
		settings() {
			return this.widget.settings ?? {}
		},
		isEmpty() {
			return this.grid.shownLayout(this.widget.key, null).length === 0
		},
	},
}
</script>

<style lang="scss" scoped>
.container-widget {
	display: flex;
	flex-direction: column;
	height: 100%;

	&--border {
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
	}

	&__empty {
		padding: calc(3 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__add {
		margin: calc(2 * var(--default-grid-baseline));
	}
}
</style>
