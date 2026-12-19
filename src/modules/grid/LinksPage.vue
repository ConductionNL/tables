<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="links-page" data-cy="linksPage">
		<NcEmptyContent v-if="groups.length === 0"
			:name="t('tables', 'No links yet')"
			:description="t('tables', 'This page has no cards to pages you can open.')" />
		<section v-for="(group, index) in groups"
			v-else
			:key="index"
			class="links-page__group">
			<h2 v-if="group.caption" class="links-page__caption">
				{{ group.caption }}
			</h2>
			<ul class="links-page__cards">
				<li v-for="card in group.cards" :key="card.pageId + card.label">
					<router-link class="links-page__card"
						data-cy="linksPageCard"
						:to="{ name: 'contextPage', params: { contextId: context.id, pageId: card.pageId } }">
						<span class="links-page__label">{{ card.label }}</span>
						<span v-if="card.description" class="links-page__description">{{ card.description }}</span>
					</router-link>
				</li>
			</ul>
		</section>
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { linkGroups } from './gridLayout.js'

export default {
	name: 'LinksPage',

	components: { NcEmptyContent },

	props: {
		context: { type: Object, required: true },
		page: { type: Object, required: true },
	},

	computed: {
		groups() {
			return linkGroups(this.page, this.context)
		},
	},

	methods: { t },
}
</script>

<style lang="scss" scoped>
.links-page {
	padding: calc(var(--default-grid-baseline) * 4);

	&__group + &__group {
		margin-top: calc(var(--default-grid-baseline) * 6);
	}

	&__cards {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
		gap: calc(var(--default-grid-baseline) * 3);
	}

	&__card {
		display: flex;
		flex-direction: column;
		gap: var(--default-grid-baseline);
		padding: calc(var(--default-grid-baseline) * 3);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		color: var(--color-main-text);

		&:hover,
		&:focus-visible {
			background-color: var(--color-background-hover);
		}
	}

	&__label {
		font-weight: bold;
	}

	&__description {
		color: var(--color-text-maxcontrast);
	}
}
</style>
