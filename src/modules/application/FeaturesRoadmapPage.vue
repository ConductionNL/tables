<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="features-roadmap" data-cy="features-roadmap">
		<NcEmptyContent v-if="isEmpty"
			:name="t('tables', 'Nothing to show yet')"
			:description="t('tables', 'This application has no features or roadmap items.')"
			data-cy="features-roadmap-empty" />
		<template v-else>
			<section v-if="content.features.length > 0" class="features-roadmap__section">
				<h2>{{ t('tables', 'Features') }}</h2>
				<ul class="features-roadmap__list" data-cy="features-list">
					<li v-for="feature in content.features" :key="'f' + feature.id">
						<button type="button"
							class="features-roadmap__item"
							:class="{ 'features-roadmap__item--selected': isSelected(feature) }"
							:aria-pressed="isSelected(feature)"
							@click="select(feature)">
							{{ feature.title }}
						</button>
					</li>
				</ul>
			</section>
			<section v-for="group in groups" :key="group.status" class="features-roadmap__section">
				<h2>{{ statusLabel(group.status) }}</h2>
				<ul class="features-roadmap__list" :data-cy="'roadmap-' + group.status">
					<li v-for="item in group.items" :key="'r' + item.id">
						<button type="button"
							class="features-roadmap__item"
							:class="{ 'features-roadmap__item--selected': isSelected(item) }"
							:aria-pressed="isSelected(item)"
							@click="select(item)">
							{{ item.title }}
						</button>
					</li>
				</ul>
			</section>
		</template>

		<Teleport :to="sidebarTarget ?? 'body'" :disabled="sidebarTarget === null">
			<NcAppSidebar v-if="selected"
				:name="selected.title"
				:subname="selected.status ? statusLabel(selected.status) : ''"
				data-cy="features-roadmap-sidebar"
				@close="selected = null">
				<p v-if="selected.description" class="features-roadmap__description">
					{{ selected.description }}
				</p>
				<p v-else class="features-roadmap__description">
					{{ t('tables', 'No description.') }}
				</p>
			</NcAppSidebar>
		</Teleport>
	</div>
</template>

<script>
import { NcAppSidebar, NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { groupByStatus, roadmapContent } from './featuresRoadmap.js'

/**
 * The optional page of an application that lists its features and its roadmap,
 * read from the page settings. Choosing an entry shows its description in the sidebar.
 */
export default {
	name: 'FeaturesRoadmapPage',

	components: {
		NcAppSidebar,
		NcEmptyContent,
	},

	props: {
		page: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			selected: null,
			sidebarTarget: null,
		}
	},

	computed: {
		content() {
			return roadmapContent(this.page)
		},
		groups() {
			return groupByStatus(this.content.roadmap)
		},
		isEmpty() {
			return this.content.features.length === 0 && this.content.roadmap.length === 0
		},
	},

	mounted() {
		// NcAppSidebar sits beside the app content, so it goes next to it in NcContent
		this.sidebarTarget = document.querySelector('#content-vue') ? '#content-vue' : null
	},

	methods: {
		t,
		statusLabel(status) {
			const labels = {
				inProgress: t('tables', 'In progress'),
				planned: t('tables', 'Planned'),
				done: t('tables', 'Done'),
			}
			return labels[status] ?? status
		},
		select(entry) {
			this.selected = entry
		},
		isSelected(entry) {
			return this.selected === entry
		},
	},
}
</script>

<style lang="scss" scoped>
.features-roadmap {
	padding: calc(var(--default-grid-baseline) * 4);

	&__section {
		margin-block-end: calc(var(--default-grid-baseline) * 6);
	}

	&__list {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		list-style: none;
		padding: 0;
	}

	&__item {
		width: 100%;
		text-align: start;
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		background: var(--color-main-background);
		color: var(--color-main-text);
		cursor: pointer;

		&:hover,
		&:focus-visible {
			background: var(--color-background-hover);
		}

		&--selected {
			border-color: var(--color-primary-element);
		}
	}

	&__description {
		padding: calc(var(--default-grid-baseline) * 3);
		white-space: pre-wrap;
	}
}
</style>
