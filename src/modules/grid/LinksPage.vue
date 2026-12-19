<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="links-page" data-cy="linksPage">
		<div v-if="canEdit && !editing" class="links-page__toolbar">
			<NcButton data-cy="linksPageEdit" @click="startEditing">
				{{ t('tables', 'Edit cards') }}
			</NcButton>
		</div>
		<form v-if="editing" class="links-page__editor" @submit.prevent="save">
			<fieldset v-for="(group, g) in draft" :key="g" class="links-page__group-editor">
				<NcTextField v-model="group.caption" :label="t('tables', 'Group caption')" />
				<div v-for="(card, c) in group.cards" :key="c" class="links-page__card-editor">
					<NcTextField v-model="card.label" :label="t('tables', 'Card label')" />
					<NcTextField v-model="card.description" :label="t('tables', 'Card description')" />
					<NcSelect v-model="card.page"
						:input-label="t('tables', 'Page it opens')"
						:options="pageOptions"
						:reduce="option => option.slug"
						label="label" />
					<NcButton variant="tertiary" @click="group.cards.splice(c, 1)">
						{{ t('tables', 'Remove card') }}
					</NcButton>
				</div>
				<NcButton @click="group.cards.push({ label: '', description: '', page: '' })">
					{{ t('tables', 'Add card') }}
				</NcButton>
				<NcButton variant="tertiary" @click="draft.splice(g, 1)">
					{{ t('tables', 'Remove group') }}
				</NcButton>
			</fieldset>
			<div class="links-page__toolbar">
				<NcButton @click="draft.push({ caption: '', cards: [] })">
					{{ t('tables', 'Add group') }}
				</NcButton>
				<NcButton @click="editing = false">
					{{ t('tables', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" type="submit" :disabled="saving" data-cy="linksPageSave">
					{{ t('tables', 'Save') }}
				</NcButton>
			</div>
		</form>
		<NcEmptyContent v-else-if="groups.length === 0"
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
import { NcButton, NcEmptyContent, NcSelect, NcTextField } from '@nextcloud/vue'
import { mapActions } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { contextPages, linkGroups, linksSettings, pageTitle } from './gridLayout.js'
import { useTablesStore } from '../../store/store.js'

export default {
	name: 'LinksPage',

	components: { NcButton, NcEmptyContent, NcSelect, NcTextField },

	props: {
		context: { type: Object, required: true },
		page: { type: Object, required: true },
		canEdit: { type: Boolean, default: false },
	},

	emits: ['saved'],

	data() {
		return { editing: false, saving: false, draft: [] }
	},

	computed: {
		groups() {
			return linkGroups(this.page, this.context)
		},
		pageOptions() {
			return contextPages(this.context)
				.filter(known => known.slug !== this.page.slug)
				.map(known => ({ slug: known.slug, label: pageTitle(known) }))
		},
	},

	methods: {
		t,
		...mapActions(useTablesStore, ['updateContextPage']),

		startEditing() {
			this.draft = (this.page.settings?.groups ?? []).map(group => ({
				caption: group.caption ?? '',
				cards: (group.cards ?? []).map(card => ({ label: card.label, description: card.description ?? '', page: card.page })),
			}))
			this.editing = true
		},

		async save() {
			this.saving = true
			const page = await this.updateContextPage({
				contextId: this.context.id,
				pageId: this.page.id,
				data: { settings: linksSettings(this.draft), version: this.page.version },
			})
			this.saving = false
			if (page) {
				this.editing = false
				this.$emit('saved', page)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.links-page {
	padding: calc(var(--default-grid-baseline) * 4);

	&__toolbar {
		display: flex;
		gap: var(--default-grid-baseline);
		margin-bottom: calc(var(--default-grid-baseline) * 4);
	}

	&__group-editor {
		display: grid;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-bottom: calc(var(--default-grid-baseline) * 4);
	}

	&__card-editor {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
		align-items: flex-end;

		> * {
			flex: 1 1 200px;
		}

		> button {
			flex: 0 0 auto;
		}
	}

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
