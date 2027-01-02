<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="public-table-element" data-cy="publicTableElement">
		<div class="content-wrapper">
			<div v-if="publicForm" class="public-form">
				<h1 class="public-form__title" data-cy="publicFormTitle">
					{{ publicForm.title }}
				</h1>
				<p v-if="publicForm.description" class="public-form__description">
					{{ publicForm.description }}
				</p>
				<FormPage :context="{ nodes: {} }"
					:page="publicFormPage"
					:share-token="tokenToUse"
					:preset-columns="publicFormColumns" />
			</div>
			<PublicMainWrapper v-else-if="tokenToUse" :token="tokenToUse" />
		</div>
	</div>
</template>

<script>
import { loadState } from '@nextcloud/initial-state'
import FormPage from '../modules/form/FormPage.vue'
import { parseCol } from '../shared/components/ncTable/mixins/columnParser.js'
import PublicMainWrapper from '../modules/main/sections/PublicMainWrapper.vue'

export default {
	name: 'PublicTableView',

	components: {
		FormPage,
		PublicMainWrapper,
	},

	props: {
		token: {
			type: String,
			default: '',
		},
	},

	data() {
		return {
			publicForm: loadState('tables', 'publicForm', null),
		}
	},

	computed: {
		// The shared form as FormPage reads a page
		publicFormPage() {
			return { title: this.publicForm.title, description: this.publicForm.description, form: this.publicForm.form }
		},
		// The form's columns parsed as the app parses columns, so a time or a checkbox is checked and shown as such
		publicFormColumns() {
			return this.publicForm.columns.map(column => parseCol(column))
		},
		tokenToUse() {
			return this.token || this.$route.params.token
		},
	},
}
</script>

<style scoped lang="scss">
.public-table-element {
	display: flex;
	flex-direction: column;

	:deep(.first-row) {
		padding-inline-start: calc(var(--default-grid-baseline) * 5);

		h1 {
			font-size: revert;
		}
	}

	:deep(.element-description) {
		padding-inline: calc(var(--default-grid-baseline) * 5);
	}

	:deep(.tables-list__table) {
		margin-top: 0;
	}
}

.public-form {
	max-width: 720px;
	width: 100%;
	margin-inline: auto;

	&__title,
	&__description {
		padding-inline: calc(2 * var(--default-grid-baseline));
	}

	&__title {
		margin-block: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 2);
		font-size: 1.8em;
		font-weight: bold;
	}

	&__description {
		color: var(--color-text-maxcontrast);
	}
}

#header {
	display: flex;
	align-items: center;
	height: 50px;
	background-color: var(--color-main-background);
	border-bottom: 1px solid var(--color-border);
	padding: 0 20px;
	flex-shrink: 0;
}

.content-wrapper {
	width: 100%;
	height: 100%;
}

.logo {
	background-image: var(--image-logo);
	background-repeat: no-repeat;
	background-size: contain;
	background-position: center;
	width: 175px;
	height: 34px;
}
</style>
