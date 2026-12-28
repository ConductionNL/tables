<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="form-widget" data-cy="formWidget">
		<div v-if="loading" class="icon-loading" />
		<FormPage v-else-if="formPage"
			:key="'form-widget-' + formPage.id"
			:context="activeContext"
			:page="formPage"
			:prefill="prefill" />
		<NcEmptyContent v-else
			:name="t('tables', 'No form chosen')"
			:description="editable ? t('tables', 'Choose a form page of this application in the settings of this widget.') : t('tables', 'This form is not available.')" />
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapActions, mapState } from 'pinia'
import FormPage from '../../form/FormPage.vue'
import { useTablesStore } from '../../../store/store.js'
import { PAGE_TYPE_FORM } from '../gridLayout.js'

/**
 * A form page of the same application, filled in on another page: each submit creates a row in
 * the table of that form, through the same route and permission check as the form page itself.
 * With a link column, on a detail page, each new row is linked to the row the page is open on.
 */
export default {
	name: 'FormWidget',
	components: {
		FormPage,
		NcEmptyContent,
	},
	inject: {
		gridDetailRow: { default: () => () => null },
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
			loading: false,
			formPage: null,
		}
	},
	computed: {
		...mapState(useTablesStore, ['activeContext']),
		// On a detail page, the link column of a quick log form gets the open row
		prefill() {
			const row = this.gridDetailRow()
			return this.settings.linkColumn && row ? { [this.settings.linkColumn]: row.rowId } : {}
		},
		// The chosen page as the application lists it, only while it is a form page
		listedPage() {
			const page = this.activeContext?.pages?.[this.settings.formPage]
			return page && page.page_type === PAGE_TYPE_FORM ? page : null
		},
	},
	watch: {
		listedPage: {
			handler() {
				this.load()
			},
			immediate: true,
		},
	},
	methods: {
		t,
		...mapActions(useTablesStore, ['loadContextPage']),
		// The application lists its pages without their form, so the form is loaded with the page
		async load() {
			this.formPage = null
			if (!this.listedPage) {
				return
			}
			this.loading = true
			try {
				const page = await this.loadContextPage({ contextId: this.activeContext.id, pageId: this.listedPage.id })
				this.formPage = page?.pageType === PAGE_TYPE_FORM ? page : null
			} catch (e) {
				this.formPage = null
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.form-widget {
	height: 100%;
	overflow: auto;
}
</style>
